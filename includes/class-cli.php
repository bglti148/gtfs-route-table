<?php
/**
 * WP-CLI commands for GTFS data management.
 *
 * Usage:
 *   wp gtfs import [--url=<feed_url>]
 *   wp gtfs status
 */

defined( 'ABSPATH' ) || exit;

class MATA_GTFS_CLI extends WP_CLI_Command {

    /**
     * Import GTFS feed data into the database.
     *
     * Downloads, extracts, validates, and imports the GTFS zip file.
     * Truncates existing data and replaces with fresh feed data.
     *
     * ## OPTIONS
     *
     * [--url=<feed_url>]
     * : Override the feed URL configured in settings.
     *
     * ## EXAMPLES
     *
     *     # Import using configured feed URL
     *     wp gtfs import
     *
     *     # Import from a specific URL
     *     wp gtfs import --url=https://example.com/gtfs.zip
     *
     * @param array $args       Positional arguments.
     * @param array $assoc_args Associative arguments.
     */
    public function import( $args, $assoc_args ) {
        $feed_url = isset( $assoc_args['url'] )
            ? $assoc_args['url']
            : get_option( 'mata_gtfs_feed_url', 'https://gtfs.mata.cadavl.com/MATA/GTFS/GTFS_MATA.zip' );

        WP_CLI::log( "Importing GTFS feed from: {$feed_url}" );
        WP_CLI::log( '' );

        $importer = new MATA_GTFS_Importer();
        $result   = $importer->import( $feed_url );

        if ( is_wp_error( $result ) ) {
            WP_CLI::error( $result->get_error_message() );
            return;
        }

        WP_CLI::log( 'Row counts:' );
        foreach ( $result as $table => $count ) {
            WP_CLI::log( sprintf( '  %-15s %s rows', $table, number_format( $count ) ) );
        }
        WP_CLI::log( '' );
        WP_CLI::success( sprintf(
            'Import complete. %s routes, %s trips, %s stop times.',
            number_format( $result['routes'] ),
            number_format( $result['trips'] ),
            number_format( $result['stop_times'] )
        ) );
    }

    /**
     * Display the current GTFS import status.
     *
     * Shows the last import timestamp, status, and row counts.
     *
     * ## EXAMPLES
     *
     *     wp gtfs status
     *
     * @param array $args       Positional arguments.
     * @param array $assoc_args Associative arguments.
     */
    public function status( $args, $assoc_args ) {
        $status = MATA_GTFS_Importer::get_last_import_status();

        if ( null === $status ) {
            WP_CLI::warning( 'No import has been run yet.' );
            return;
        }

        WP_CLI::log( 'Last GTFS Import' );
        WP_CLI::log( str_repeat( '-', 40 ) );
        WP_CLI::log( sprintf( '  Timestamp:  %s', $status['timestamp'] ) );
        WP_CLI::log( sprintf( '  Status:     %s', $status['status'] ) );

        if ( 'failed' === $status['status'] && ! empty( $status['error'] ) ) {
            WP_CLI::log( sprintf( '  Error:      %s', $status['error'] ) );
        }

        if ( ! empty( $status['row_counts'] ) ) {
            WP_CLI::log( '' );
            WP_CLI::log( 'Row counts:' );
            foreach ( $status['row_counts'] as $table => $count ) {
                WP_CLI::log( sprintf( '  %-15s %s rows', $table, number_format( $count ) ) );
            }
        }

        // Show next scheduled import.
        $next_run = wp_next_scheduled( 'mata_gtfs_daily_import' );
        if ( $next_run ) {
            WP_CLI::log( '' );
            WP_CLI::log( sprintf(
                '  Next import: %s',
                get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_run ), 'Y-m-d g:i a' )
            ) );
        }

        // Show feed URL.
        $feed_url = get_option( 'mata_gtfs_feed_url', 'https://gtfs.mata.cadavl.com/MATA/GTFS/GTFS_MATA.zip' );
        WP_CLI::log( sprintf( '  Feed URL:   %s', $feed_url ) );
    }
}
