<?php
/**
 * GTFS feed importer.
 *
 * Downloads, extracts, validates, and imports GTFS feed data
 * into the 6 custom MySQL tables. Uses batched INSERT statements
 * with $wpdb->prepare() and transaction wrapping.
 */

defined( 'ABSPATH' ) || exit;

class MATA_GTFS_Importer {

    /**
     * Batch size for INSERT statements.
     * 500 rows per query balances speed vs. MySQL max_allowed_packet.
     */
    const BATCH_SIZE = 500;

    /**
     * CSV-to-table column mappings.
     * Keys are GTFS filenames, values define the target table and column map.
     * The column map keys are CSV header names, values are DB column names.
     *
     * @var array
     */
    private $file_mappings = array(
        'routes.txt' => array(
            'table'   => 'gtfs_routes',
            'columns' => array(
                'route_id'         => 'route_id',
                'agency_id'        => 'agency_id',
                'route_short_name' => 'route_short_name',
                'route_long_name'  => 'route_long_name',
                'route_type'       => 'route_type',
                'route_color'      => 'route_color',
                'route_text_color' => 'route_text_color',
            ),
            'placeholders' => array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' ),
        ),
        'calendar.txt' => array(
            'table'   => 'gtfs_calendar',
            'columns' => array(
                'service_id' => 'service_id',
                'monday'     => 'monday',
                'tuesday'    => 'tuesday',
                'wednesday'  => 'wednesday',
                'thursday'   => 'thursday',
                'friday'     => 'friday',
                'saturday'   => 'saturday',
                'sunday'     => 'sunday',
                'start_date' => 'start_date',
                'end_date'   => 'end_date',
            ),
            'placeholders' => array( '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s' ),
        ),
        'calendar_dates.txt' => array(
            'table'   => 'gtfs_calendar_dates',
            'columns' => array(
                'service_id'     => 'service_id',
                'date'           => 'exception_date',
                'exception_type' => 'exception_type',
            ),
            'placeholders' => array( '%s', '%s', '%d' ),
        ),
        'trips.txt' => array(
            'table'   => 'gtfs_trips',
            'columns' => array(
                'trip_id'       => 'trip_id',
                'route_id'      => 'route_id',
                'service_id'    => 'service_id',
                'trip_headsign' => 'trip_headsign',
                'direction_id'  => 'direction_id',
                'block_id'      => 'block_id',
                'shape_id'      => 'shape_id',
            ),
            'placeholders' => array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' ),
        ),
        'stops.txt' => array(
            'table'   => 'gtfs_stops',
            'columns' => array(
                'stop_id'        => 'stop_id',
                'stop_name'      => 'stop_name',
                'stop_lat'       => 'stop_lat',
                'stop_lon'       => 'stop_lon',
                'parent_station' => 'parent_station',
            ),
            'placeholders' => array( '%s', '%s', '%s', '%s', '%s' ),
        ),
        'stop_times.txt' => array(
            'table'   => 'gtfs_stop_times',
            'columns' => array(
                'trip_id'        => 'trip_id',
                'arrival_time'   => 'arrival_time',
                'departure_time' => 'departure_time',
                'stop_id'        => 'stop_id',
                'stop_sequence'  => 'stop_sequence',
                'timepoint'      => 'timepoint',
            ),
            'placeholders' => array( '%s', '%s', '%s', '%s', '%d', '%d' ),
        ),
    );

    /**
     * Required GTFS files. Import fails if any are missing.
     *
     * @var array
     */
    private $required_files = array(
        'routes.txt',
        'calendar.txt',
        'trips.txt',
        'stops.txt',
        'stop_times.txt',
    );

    /**
     * Run a full GTFS import.
     *
     * @param string $feed_url URL of the GTFS zip file.
     * @return array|WP_Error Row counts on success, WP_Error on failure.
     */
    public function import( $feed_url ) {
        $zip_path = $this->download_feed( $feed_url );
        if ( is_wp_error( $zip_path ) ) {
            $this->log_import_failure( $zip_path->get_error_message() );
            return $zip_path;
        }

        $extract_dir = $this->extract_feed( $zip_path );
        @unlink( $zip_path );
        if ( is_wp_error( $extract_dir ) ) {
            $this->log_import_failure( $extract_dir->get_error_message() );
            return $extract_dir;
        }

        $valid = $this->validate_feed( $extract_dir );
        if ( is_wp_error( $valid ) ) {
            $this->cleanup_dir( $extract_dir );
            $this->log_import_failure( $valid->get_error_message() );
            return $valid;
        }

        $counts = $this->parse_and_insert( $extract_dir );
        $this->cleanup_dir( $extract_dir );

        if ( is_wp_error( $counts ) ) {
            $this->log_import_failure( $counts->get_error_message() );
            return $counts;
        }

        $this->clear_cache();

        update_option( 'mata_gtfs_last_import', array(
            'timestamp'  => current_time( 'mysql' ),
            'row_counts' => $counts,
            'status'     => 'success',
        ) );

        return $counts;
    }

    /**
     * Download the GTFS zip file to a temporary location.
     *
     * @param string $feed_url URL to download.
     * @return string|WP_Error Path to downloaded file, or error.
     */
    private function download_feed( $feed_url ) {
        $feed_url = esc_url_raw( $feed_url );
        $tmp_file = wp_tempnam( 'gtfs_feed_' );

        $response = wp_remote_get( $feed_url, array(
            'timeout'  => 60,
            'stream'   => true,
            'filename' => $tmp_file,
        ) );

        if ( is_wp_error( $response ) ) {
            @unlink( $tmp_file );
            return new WP_Error( 'download_failed', 'Failed to download GTFS feed: ' . $response->get_error_message() );
        }

        $code = wp_remote_retrieve_response_code( $response );
        if ( 200 !== $code ) {
            @unlink( $tmp_file );
            return new WP_Error( 'download_failed', "GTFS feed returned HTTP {$code}" );
        }

        return $tmp_file;
    }

    /**
     * Extract a GTFS zip file to a temporary directory.
     *
     * @param string $zip_path Path to the zip file.
     * @return string|WP_Error Path to extracted directory, or error.
     */
    private function extract_feed( $zip_path ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'zip_missing', 'ZipArchive PHP extension is required' );
        }

        $zip = new ZipArchive();
        $result = $zip->open( $zip_path );

        if ( true !== $result ) {
            return new WP_Error( 'zip_open_failed', 'Could not open GTFS zip file' );
        }

        $extract_dir = sys_get_temp_dir() . '/gtfs_extract_' . uniqid();
        wp_mkdir_p( $extract_dir );

        $zip->extractTo( $extract_dir );
        $zip->close();

        return $extract_dir;
    }

    /**
     * Validate that required GTFS files exist in the extracted directory.
     *
     * @param string $extract_dir Path to extracted files.
     * @return true|WP_Error True if valid, error listing missing files.
     */
    private function validate_feed( $extract_dir ) {
        $missing = array();

        foreach ( $this->required_files as $file ) {
            if ( ! file_exists( $extract_dir . '/' . $file ) ) {
                $missing[] = $file;
            }
        }

        if ( ! empty( $missing ) ) {
            return new WP_Error(
                'missing_files',
                'GTFS feed is missing required files: ' . implode( ', ', $missing )
            );
        }

        return true;
    }

    /**
     * Parse all CSV files and insert into database tables.
     * Wraps the operation in a transaction for atomicity.
     *
     * @param string $extract_dir Path to extracted GTFS files.
     * @return array|WP_Error Associative array of table => row count, or error.
     */
    private function parse_and_insert( $extract_dir ) {
        global $wpdb;

        $wpdb->query( 'START TRANSACTION' );

        MATA_GTFS_Database::truncate_tables();

        $counts = array();

        // Import in dependency order.
        $import_order = array(
            'routes.txt',
            'calendar.txt',
            'calendar_dates.txt',
            'trips.txt',
            'stops.txt',
            'stop_times.txt',
        );

        foreach ( $import_order as $filename ) {
            $filepath = $extract_dir . '/' . $filename;

            // calendar_dates.txt is optional and may be empty or missing.
            if ( ! file_exists( $filepath ) ) {
                if ( 'calendar_dates.txt' === $filename ) {
                    $counts['calendar_dates'] = 0;
                    continue;
                }
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'file_missing', "Required file {$filename} not found during import" );
            }

            $mapping = $this->file_mappings[ $filename ];
            $result  = $this->import_csv( $filepath, $mapping );

            if ( is_wp_error( $result ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $result;
            }

            // Use short table name as key (strip gtfs_ prefix).
            $short_name = str_replace( 'gtfs_', '', $mapping['table'] );
            $counts[ $short_name ] = $result;
        }

        $wpdb->query( 'COMMIT' );

        return $counts;
    }

    /**
     * Import a single CSV file into its target table.
     *
     * @param string $filepath Full path to the CSV file.
     * @param array  $mapping  Table name, column map, and placeholders.
     * @return int|WP_Error Number of rows imported, or error.
     */
    private function import_csv( $filepath, $mapping ) {
        global $wpdb;

        $handle = fopen( $filepath, 'r' );
        if ( false === $handle ) {
            return new WP_Error( 'csv_open_failed', "Could not open {$filepath}" );
        }

        // Read header row and map CSV columns to DB columns.
        $header = fgetcsv( $handle );
        if ( false === $header || empty( $header ) ) {
            fclose( $handle );
            return new WP_Error( 'csv_empty', "CSV file is empty: {$filepath}" );
        }

        // Strip BOM from first header field if present.
        $header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $header[0] );

        // Trim whitespace from headers.
        $header = array_map( 'trim', $header );

        // Build index map: CSV column position → DB column name.
        $col_map = array();
        foreach ( $mapping['columns'] as $csv_col => $db_col ) {
            $pos = array_search( $csv_col, $header, true );
            if ( false !== $pos ) {
                $col_map[ $pos ] = $db_col;
            }
        }

        $table_name    = $wpdb->prefix . $mapping['table'];
        $db_columns    = array_values( $mapping['columns'] );
        $col_list      = implode( ', ', $db_columns );
        $placeholders  = $mapping['placeholders'];
        $row_template  = '(' . implode( ', ', $placeholders ) . ')';

        $batch       = array();
        $batch_vals  = array();
        $total_rows  = 0;

        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            // Build ordered values array matching DB column order.
            $values = array();
            foreach ( $mapping['columns'] as $csv_col => $db_col ) {
                $pos = array_search( $csv_col, $header, true );
                $values[] = ( false !== $pos && isset( $row[ $pos ] ) ) ? trim( $row[ $pos ] ) : '';
            }

            $batch[]    = $row_template;
            $batch_vals = array_merge( $batch_vals, $values );
            $total_rows++;

            if ( count( $batch ) >= self::BATCH_SIZE ) {
                $sql = "INSERT INTO {$table_name} ({$col_list}) VALUES " . implode( ', ', $batch );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $result = $wpdb->query( $wpdb->prepare( $sql, $batch_vals ) );

                if ( false === $result ) {
                    fclose( $handle );
                    return new WP_Error( 'insert_failed', "Database insert failed for {$mapping['table']}: {$wpdb->last_error}" );
                }

                $batch      = array();
                $batch_vals = array();
            }
        }

        // Flush remaining rows.
        if ( ! empty( $batch ) ) {
            $sql = "INSERT INTO {$table_name} ({$col_list}) VALUES " . implode( ', ', $batch );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $result = $wpdb->query( $wpdb->prepare( $sql, $batch_vals ) );

            if ( false === $result ) {
                fclose( $handle );
                return new WP_Error( 'insert_failed', "Database insert failed for {$mapping['table']}: {$wpdb->last_error}" );
            }
        }

        fclose( $handle );

        return $total_rows;
    }

    /**
     * Clear all GTFS transient caches.
     */
    public function clear_cache() {
        global $wpdb;

        $like_transient = $wpdb->esc_like( '_transient_mata_gtfs_' ) . '%';
        $like_timeout   = $wpdb->esc_like( '_transient_timeout_mata_gtfs_' ) . '%';

        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $like_transient,
            $like_timeout
        ) );
    }

    /**
     * Get the last import status from options.
     *
     * @return array|null Import status array or null if never imported.
     */
    public static function get_last_import_status() {
        return get_option( 'mata_gtfs_last_import', null );
    }

    /**
     * Log an import failure to options.
     *
     * @param string $message Error message.
     */
    private function log_import_failure( $message ) {
        update_option( 'mata_gtfs_last_import', array(
            'timestamp' => current_time( 'mysql' ),
            'status'    => 'failed',
            'error'     => $message,
        ) );

        error_log( 'MATA GTFS import failed: ' . $message );
    }

    /**
     * Recursively delete a temporary directory.
     *
     * @param string $dir Directory path to remove.
     */
    private function cleanup_dir( $dir ) {
        if ( ! is_dir( $dir ) ) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ( $files as $file ) {
            if ( $file->isDir() ) {
                rmdir( $file->getRealPath() );
            } else {
                unlink( $file->getRealPath() );
            }
        }

        rmdir( $dir );
    }
}
