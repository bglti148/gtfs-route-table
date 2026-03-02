<?php
/**
 * MATA GTFS Timetable uninstall handler.
 *
 * Removes all plugin data: tables, options, transients, and cron events.
 * Only runs when the plugin is deleted through the WordPress admin.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once plugin_dir_path( __FILE__ ) . 'includes/class-database.php';

// Need the version constant for the database class.
if ( ! defined( 'MATA_GTFS_VERSION' ) ) {
    define( 'MATA_GTFS_VERSION', '1.0.0' );
}

// Drop all 6 custom tables.
MATA_GTFS_Database::drop_tables();

// Remove plugin options.
delete_option( 'mata_gtfs_db_version' );
delete_option( 'mata_gtfs_feed_url' );
delete_option( 'mata_gtfs_last_import' );

// Clear all transient caches.
global $wpdb;
$like_transient = $wpdb->esc_like( '_transient_mata_gtfs_' ) . '%';
$like_timeout   = $wpdb->esc_like( '_transient_timeout_mata_gtfs_' ) . '%';

$wpdb->query( $wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
    $like_transient,
    $like_timeout
) );

// Clear scheduled cron event.
wp_clear_scheduled_hook( 'mata_gtfs_daily_import' );
