<?php
/**
 * REST API endpoints for GTFS schedule data.
 *
 * Provides two public endpoints:
 * - GET  /wp-json/mata/v1/routes   — All routes for the dropdown
 * - POST /wp-json/mata/v1/schedule — Timetable for a route + date
 */

defined( 'ABSPATH' ) || exit;

class MATA_GTFS_REST_API {

    /**
     * Constructor. Registers REST routes on rest_api_init.
     */
    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
    }

    /**
     * Register the two REST API endpoints.
     */
    public function register_routes() {
        register_rest_route( 'mata/v1', '/routes', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'get_routes' ),
            'permission_callback' => '__return_true',
        ) );

        register_rest_route( 'mata/v1', '/schedule', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'get_schedule' ),
            'permission_callback' => '__return_true',
            'args'                => array(
                'route_id' => array(
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function ( $value ) {
                        return is_string( $value ) && preg_match( '/^[0-9]{1,3}$/', $value );
                    },
                ),
                'date'     => array(
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function ( $value ) {
                        return is_string( $value )
                            && (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value )
                            && false !== strtotime( $value );
                    },
                ),
            ),
        ) );
    }

    /**
     * GET /routes — Return all routes, cached via transient.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function get_routes( $request ) {
        $cached = get_transient( 'mata_gtfs_routes' );
        // Validate cached data has agency_id (added in v1.1). Stale cache
        // from a prior version won't have it, so re-query the database.
        if ( false !== $cached && is_array( $cached ) && ! empty( $cached ) && isset( $cached[0]->agency_id ) ) {
            return rest_ensure_response( $cached );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'gtfs_routes';

        $routes = $wpdb->get_results(
            "SELECT route_id, agency_id, route_short_name, route_long_name, route_color, route_text_color
             FROM {$table}
             ORDER BY CAST(route_id AS UNSIGNED)"
        ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if ( null === $routes ) {
            return new WP_Error( 'db_error', 'Failed to query routes', array( 'status' => 500 ) );
        }

        set_transient( 'mata_gtfs_routes', $routes );

        return rest_ensure_response( $routes );
    }

    /**
     * POST /schedule — Return timetable for a route and date.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error
     */
    public function get_schedule( $request ) {
        global $wpdb;

        $route_id = $request->get_param( 'route_id' );
        $date     = $request->get_param( 'date' );
        $tables   = MATA_GTFS_Database::get_table_names();

        // 1. Resolve active service_id(s) for this date.
        $service_ids = $this->resolve_service_ids( $date, $tables );
        if ( is_wp_error( $service_ids ) ) {
            return $service_ids;
        }

        // Check transient cache (use first service_id as cache key).
        $cache_key = 'mata_gtfs_schedule_' . $route_id . '_' . $service_ids[0];
        $cached    = get_transient( $cache_key );
        if ( false !== $cached ) {
            return rest_ensure_response( $cached );
        }

        // 2. Get route info.
        $route = $wpdb->get_row( $wpdb->prepare(
            "SELECT route_id, route_short_name, route_long_name, route_color, route_text_color
             FROM {$tables['routes']}
             WHERE route_id = %s",
            $route_id
        ) );

        if ( null === $route ) {
            return new WP_Error( 'invalid_route', 'Route not found', array( 'status' => 404 ) );
        }

        // 3. Get trips for this route and service.
        $service_placeholders = implode( ',', array_fill( 0, count( $service_ids ), '%s' ) );
        $trip_params          = array_merge( array( $route_id ), $service_ids );

        $trips = $wpdb->get_results( $wpdb->prepare(
            "SELECT trip_id, trip_headsign, direction_id, shape_id
             FROM {$tables['trips']}
             WHERE route_id = %s AND service_id IN ({$service_placeholders})
             ORDER BY direction_id, trip_id",
            $trip_params
        ) );

        if ( empty( $trips ) ) {
            return new WP_Error( 'no_trips', 'No trips found for this route and date', array( 'status' => 404 ) );
        }

        // 4. Get timepoint stop_times for all trips.
        $trip_ids             = wp_list_pluck( $trips, 'trip_id' );
        $trip_placeholders    = implode( ',', array_fill( 0, count( $trip_ids ), '%s' ) );

        $stop_times = $wpdb->get_results( $wpdb->prepare(
            "SELECT st.trip_id, st.stop_id, s.stop_name, st.arrival_time, st.stop_sequence
             FROM {$tables['stop_times']} st
             JOIN {$tables['stops']} s ON st.stop_id = s.stop_id
             WHERE st.trip_id IN ({$trip_placeholders})
               AND st.timepoint = 1
             ORDER BY st.trip_id, st.stop_sequence",
            $trip_ids
        ) );

        // 5. Group stop_times by trip_id.
        $times_by_trip = array();
        foreach ( $stop_times as $st ) {
            $times_by_trip[ $st->trip_id ][] = $st;
        }

        // 6. Group trips by direction and build response.
        $directions_data = array();
        foreach ( $trips as $trip ) {
            $dir = (int) $trip->direction_id;
            if ( ! isset( $directions_data[ $dir ] ) ) {
                $directions_data[ $dir ] = array(
                    'headsign' => $trip->trip_headsign,
                    'trips'    => array(),
                );
            }
            $directions_data[ $dir ]['trips'][] = $trip;
        }

        // 7. For each direction, build stop columns and trip times.
        $directions = array();
        foreach ( $directions_data as $dir_id => $dir_data ) {
            $stop_order = $this->build_stop_order( $dir_data['trips'], $times_by_trip );

            $trip_rows = array();
            foreach ( $dir_data['trips'] as $trip ) {
                $trip_stops = isset( $times_by_trip[ $trip->trip_id ] ) ? $times_by_trip[ $trip->trip_id ] : array();

                // Build times array by walking through the trip's stops in sequence
                // order and matching each to the next unmatched position in stop_order.
                // This handles loop routes where the same stop_id appears twice
                // (e.g., Route 30 inbound: Airways → Brooks → Airways).
                $times     = array_fill( 0, count( $stop_order ), null );
                $raw_times = array_fill( 0, count( $stop_order ), null );
                $matched   = array_fill( 0, count( $stop_order ), false );

                foreach ( $trip_stops as $ts ) {
                    // Find the next unmatched column with this stop_id.
                    for ( $k = 0; $k < count( $stop_order ); $k++ ) {
                        if ( ! $matched[ $k ] && $stop_order[ $k ]['stop_id'] === $ts->stop_id ) {
                            $times[ $k ]     = $this->format_gtfs_time( $ts->arrival_time );
                            $raw_times[ $k ] = $ts->arrival_time;
                            $matched[ $k ]   = true;
                            break;
                        }
                    }
                }

                // Skip trips that have no timepoint data.
                $has_times = false;
                foreach ( $times as $t ) {
                    if ( null !== $t ) {
                        $has_times = true;
                        break;
                    }
                }
                if ( ! $has_times ) {
                    continue;
                }

                // Get first raw time for chronological sorting (e.g., "04:15:00").
                $sort_time = 'zzz';
                foreach ( $raw_times as $rt ) {
                    if ( null !== $rt ) {
                        $sort_time = $rt;
                        break;
                    }
                }

                $trip_rows[] = array(
                    'trip_id'   => $trip->trip_id,
                    'times'     => $times,
                    'sort_time' => $sort_time,
                );
            }

            // Sort trips chronologically using raw GTFS times (HH:MM:SS, zero-padded).
            usort( $trip_rows, function ( $a, $b ) {
                return strcmp( $a['sort_time'], $b['sort_time'] );
            } );

            // Remove sort_time from response data.
            foreach ( $trip_rows as &$row ) {
                unset( $row['sort_time'] );
            }
            unset( $row );

            $directions[] = array(
                'direction_id' => $dir_id,
                'headsign'     => $dir_data['headsign'],
                'stops'        => $stop_order,
                'trips'        => $trip_rows,
            );
        }

        // 8. Determine service type label.
        $service_type = $this->get_service_type_label( $date );

        // 9. Get validity window from calendar.
        $validity = $wpdb->get_row( $wpdb->prepare(
            "SELECT start_date, end_date
             FROM {$tables['calendar']}
             WHERE service_id = %s",
            $service_ids[0]
        ) );

        // 10. Build final response.
        $response = array(
            'route'        => array(
                'route_id'         => $route->route_id,
                'route_short_name' => $route->route_short_name,
                'route_long_name'  => $route->route_long_name,
                'route_color'      => $route->route_color,
            ),
            'service_date' => $date,
            'service_type' => $service_type,
            'validity'     => array(
                'start_date' => $validity ? $validity->start_date : $date,
                'end_date'   => $validity ? $validity->end_date : $date,
            ),
            'directions'   => $directions,
        );

        set_transient( $cache_key, $response );

        return rest_ensure_response( $response );
    }

    /**
     * Resolve active service_id(s) for a given date.
     *
     * Checks calendar for the day-of-week match within the date range,
     * then applies calendar_dates exceptions.
     *
     * @param string $date  Date in YYYY-MM-DD format.
     * @param array  $tables Table names from MATA_GTFS_Database.
     * @return array|WP_Error Array of service_id strings, or error.
     */
    private function resolve_service_ids( $date, $tables ) {
        global $wpdb;

        $timestamp = strtotime( $date );
        $day_name  = strtolower( date( 'l', $timestamp ) );

        // Validate the day column name to prevent SQL injection.
        $valid_days = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );
        if ( ! in_array( $day_name, $valid_days, true ) ) {
            return new WP_Error( 'invalid_date', 'Could not determine day of week', array( 'status' => 400 ) );
        }

        // Query calendar: which service_ids are active on this day of week and date range?
        $service_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT service_id FROM {$tables['calendar']}
             WHERE {$day_name} = 1
               AND start_date <= %s
               AND end_date >= %s",
            $date,
            $date
        ) );

        // Apply calendar_dates exceptions.
        $exceptions = $wpdb->get_results( $wpdb->prepare(
            "SELECT service_id, exception_type FROM {$tables['calendar_dates']}
             WHERE exception_date = %s",
            $date
        ) );

        foreach ( $exceptions as $exc ) {
            if ( 1 === (int) $exc->exception_type ) {
                // Service added for this date.
                if ( ! in_array( $exc->service_id, $service_ids, true ) ) {
                    $service_ids[] = $exc->service_id;
                }
            } elseif ( 2 === (int) $exc->exception_type ) {
                // Service removed for this date.
                $service_ids = array_values( array_diff( $service_ids, array( $exc->service_id ) ) );
            }
        }

        if ( empty( $service_ids ) ) {
            return new WP_Error( 'no_service', 'No service on this date', array( 'status' => 404 ) );
        }

        return $service_ids;
    }

    /**
     * Build the ordered list of stop columns for a direction.
     *
     * For branching routes, merges stops from all trip variants into
     * a single ordered sequence. The trip with the most timepoint stops
     * provides the base order; additional stops from other trips are
     * inserted at their correct sequence position.
     *
     * @param array $trips         Trip objects for one direction.
     * @param array $times_by_trip Stop times grouped by trip_id.
     * @return array Ordered stop list: [ { stop_id, stop_name }, ... ]
     */
    private function build_stop_order( $trips, $times_by_trip ) {
        // Collect stops-per-trip as ordered arrays.
        $trip_stops = array();
        foreach ( $trips as $trip ) {
            if ( ! isset( $times_by_trip[ $trip->trip_id ] ) ) {
                continue;
            }
            $stops = array();
            foreach ( $times_by_trip[ $trip->trip_id ] as $st ) {
                $stops[] = array(
                    'stop_id'       => $st->stop_id,
                    'stop_name'     => $st->stop_name,
                    'stop_sequence' => (int) $st->stop_sequence,
                );
            }
            if ( ! empty( $stops ) ) {
                $trip_stops[] = $stops;
            }
        }

        if ( empty( $trip_stops ) ) {
            return array();
        }

        // Find the trip with the most timepoint stops (base sequence).
        usort( $trip_stops, function ( $a, $b ) {
            return count( $b ) - count( $a );
        } );

        $base = $trip_stops[0];
        $merged = array();
        $merged_ids = array();

        foreach ( $base as $stop ) {
            $merged[] = array(
                'stop_id'   => $stop['stop_id'],
                'stop_name' => $stop['stop_name'],
            );
            $merged_ids[] = $stop['stop_id'];
        }

        // Merge additional stops from other trips.
        for ( $i = 1; $i < count( $trip_stops ); $i++ ) {
            foreach ( $trip_stops[ $i ] as $idx => $stop ) {
                if ( in_array( $stop['stop_id'], $merged_ids, true ) ) {
                    continue;
                }

                // Find the best insertion point using stop_sequence.
                $insert_pos = count( $merged );
                for ( $j = 0; $j < count( $merged ); $j++ ) {
                    // Find the sequence number of the current merged stop in this trip.
                    $merged_seq = $this->find_stop_sequence( $merged[ $j ]['stop_id'], $trip_stops[ $i ] );
                    if ( $merged_seq !== null && $stop['stop_sequence'] < $merged_seq ) {
                        $insert_pos = $j;
                        break;
                    }
                }

                array_splice( $merged, $insert_pos, 0, array( array(
                    'stop_id'   => $stop['stop_id'],
                    'stop_name' => $stop['stop_name'],
                ) ) );
                $merged_ids = wp_list_pluck( $merged, 'stop_id' );
            }
        }

        return $merged;
    }

    /**
     * Find the stop_sequence for a stop_id within a trip's stop list.
     *
     * @param string $stop_id   Stop ID to find.
     * @param array  $trip_stops Array of stop arrays with stop_id and stop_sequence.
     * @return int|null The stop_sequence, or null if not found.
     */
    private function find_stop_sequence( $stop_id, $trip_stops ) {
        foreach ( $trip_stops as $stop ) {
            if ( $stop['stop_id'] === $stop_id ) {
                return $stop['stop_sequence'];
            }
        }
        return null;
    }

    /**
     * Format a GTFS time string for display.
     *
     * GTFS times can exceed 24:00:00 for trips past midnight.
     * "04:15:00" → "4:15am", "13:30:00" → "1:30pm", "25:15:00" → "1:15am"
     *
     * @param string $time_str GTFS time in "HH:MM:SS" format.
     * @return string Formatted time like "4:15am".
     */
    private function format_gtfs_time( $time_str ) {
        $parts   = explode( ':', $time_str );
        $hours   = (int) $parts[0];
        $minutes = isset( $parts[1] ) ? $parts[1] : '00';

        // Handle past-midnight times (25:15:00 → 1:15am).
        $hours = $hours % 24;

        $period = $hours >= 12 ? 'pm' : 'am';
        $display_hour = $hours % 12;
        if ( 0 === $display_hour ) {
            $display_hour = 12;
        }

        return $display_hour . ':' . $minutes . $period;
    }

    /**
     * Determine the service type label for display.
     *
     * @param string $date Date in YYYY-MM-DD format.
     * @return string "weekday", "saturday", or "sunday"
     */
    private function get_service_type_label( $date ) {
        $day_num = (int) date( 'w', strtotime( $date ) );

        if ( 0 === $day_num ) {
            return 'sunday';
        }
        if ( 6 === $day_num ) {
            return 'saturday';
        }
        return 'weekday';
    }
}
