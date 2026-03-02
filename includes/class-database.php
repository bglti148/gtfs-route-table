<?php
/**
 * Database table management for GTFS data.
 *
 * Creates, upgrades, truncates, and drops the 6 custom tables
 * used to store GTFS feed data.
 */

defined( 'ABSPATH' ) || exit;

class MATA_GTFS_Database {

    /**
     * Create all 6 GTFS tables using dbDelta().
     */
    public static function create_tables() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // Routes
        dbDelta( "CREATE TABLE {$wpdb->prefix}gtfs_routes (
            route_id VARCHAR(10) NOT NULL,
            agency_id VARCHAR(10),
            route_short_name VARCHAR(50),
            route_long_name VARCHAR(255),
            route_type TINYINT,
            route_color VARCHAR(6),
            route_text_color VARCHAR(6),
            PRIMARY KEY  (route_id)
        ) $charset_collate;" );

        // Calendar
        dbDelta( "CREATE TABLE {$wpdb->prefix}gtfs_calendar (
            service_id VARCHAR(20) NOT NULL,
            monday TINYINT NOT NULL DEFAULT 0,
            tuesday TINYINT NOT NULL DEFAULT 0,
            wednesday TINYINT NOT NULL DEFAULT 0,
            thursday TINYINT NOT NULL DEFAULT 0,
            friday TINYINT NOT NULL DEFAULT 0,
            saturday TINYINT NOT NULL DEFAULT 0,
            sunday TINYINT NOT NULL DEFAULT 0,
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            PRIMARY KEY  (service_id)
        ) $charset_collate;" );

        // Calendar Dates (exceptions)
        dbDelta( "CREATE TABLE {$wpdb->prefix}gtfs_calendar_dates (
            service_id VARCHAR(20) NOT NULL,
            exception_date DATE NOT NULL,
            exception_type TINYINT NOT NULL,
            PRIMARY KEY  (service_id, exception_date)
        ) $charset_collate;" );

        // Trips
        dbDelta( "CREATE TABLE {$wpdb->prefix}gtfs_trips (
            trip_id VARCHAR(50) NOT NULL,
            route_id VARCHAR(10) NOT NULL,
            service_id VARCHAR(20) NOT NULL,
            trip_headsign VARCHAR(255),
            direction_id TINYINT NOT NULL,
            block_id VARCHAR(20),
            shape_id VARCHAR(50),
            PRIMARY KEY  (trip_id),
            KEY idx_route_service_dir (route_id, service_id, direction_id)
        ) $charset_collate;" );

        // Stops
        dbDelta( "CREATE TABLE {$wpdb->prefix}gtfs_stops (
            stop_id VARCHAR(50) NOT NULL,
            stop_name VARCHAR(255),
            stop_lat DECIMAL(10,6),
            stop_lon DECIMAL(10,6),
            parent_station VARCHAR(50),
            PRIMARY KEY  (stop_id)
        ) $charset_collate;" );

        // Stop Times
        dbDelta( "CREATE TABLE {$wpdb->prefix}gtfs_stop_times (
            trip_id VARCHAR(50) NOT NULL,
            arrival_time VARCHAR(8) NOT NULL,
            departure_time VARCHAR(8) NOT NULL,
            stop_id VARCHAR(50) NOT NULL,
            stop_sequence INT NOT NULL,
            timepoint TINYINT NOT NULL DEFAULT 0,
            PRIMARY KEY  (trip_id, stop_sequence),
            KEY idx_trip_timepoint (trip_id, timepoint)
        ) $charset_collate;" );

        update_option( 'mata_gtfs_db_version', MATA_GTFS_VERSION );
    }

    /**
     * Drop all 6 GTFS tables. Called from uninstall.php only.
     */
    public static function drop_tables() {
        global $wpdb;

        $tables = array(
            'gtfs_stop_times',
            'gtfs_stops',
            'gtfs_trips',
            'gtfs_calendar_dates',
            'gtfs_calendar',
            'gtfs_routes',
        );

        foreach ( $tables as $table ) {
            $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    /**
     * Truncate all 6 GTFS tables for a fresh import.
     */
    public static function truncate_tables() {
        global $wpdb;

        $tables = array(
            'gtfs_stop_times',
            'gtfs_stops',
            'gtfs_trips',
            'gtfs_calendar_dates',
            'gtfs_calendar',
            'gtfs_routes',
        );

        foreach ( $tables as $table ) {
            $wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    /**
     * Check if database schema needs upgrading.
     * Called on admin_init to handle plugin updates.
     */
    public static function maybe_upgrade() {
        $installed_version = get_option( 'mata_gtfs_db_version', '0' );

        if ( version_compare( $installed_version, MATA_GTFS_VERSION, '<' ) ) {
            self::create_tables();
        }
    }

    /**
     * Get all table names with prefix.
     *
     * @return array Table names.
     */
    public static function get_table_names() {
        global $wpdb;

        return array(
            'routes'         => $wpdb->prefix . 'gtfs_routes',
            'calendar'       => $wpdb->prefix . 'gtfs_calendar',
            'calendar_dates' => $wpdb->prefix . 'gtfs_calendar_dates',
            'trips'          => $wpdb->prefix . 'gtfs_trips',
            'stops'          => $wpdb->prefix . 'gtfs_stops',
            'stop_times'     => $wpdb->prefix . 'gtfs_stop_times',
        );
    }
}
