<?php
/**
 * Plugin Name: MATA GTFS Timetable
 * Plugin URI:  https://www.americaneagle.com
 * Description: Dynamic GTFS timetable system for Memphis Area Transit Authority. Imports GTFS feed data, serves schedule queries through REST API, and renders interactive timetables via a Gutenberg block.
 * Version:     1.0.0
 * Author:      Americaneagle.com
 * Author URI:  https://www.americaneagle.com
 * License:     GPL-2.0-or-later
 * Text Domain: mata-gtfs
 */

defined( 'ABSPATH' ) || exit;

define( 'MATA_GTFS_VERSION', '1.0.0' );
define( 'MATA_GTFS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MATA_GTFS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MATA_GTFS_PLUGIN_FILE', __FILE__ );

require_once MATA_GTFS_PLUGIN_DIR . 'includes/class-database.php';
require_once MATA_GTFS_PLUGIN_DIR . 'includes/class-importer.php';
require_once MATA_GTFS_PLUGIN_DIR . 'includes/class-rest-api.php';
require_once MATA_GTFS_PLUGIN_DIR . 'includes/class-admin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    require_once MATA_GTFS_PLUGIN_DIR . 'includes/class-cli.php';
    WP_CLI::add_command( 'gtfs', 'MATA_GTFS_CLI' );
}

/**
 * Plugin activation: create tables and schedule cron.
 */
function mata_gtfs_activate() {
    MATA_GTFS_Database::create_tables();

    if ( ! wp_next_scheduled( 'mata_gtfs_daily_import' ) ) {
        wp_schedule_event( time(), 'daily', 'mata_gtfs_daily_import' );
    }
}
register_activation_hook( MATA_GTFS_PLUGIN_FILE, 'mata_gtfs_activate' );

/**
 * Plugin deactivation: clear cron only (preserve tables for reactivation).
 */
function mata_gtfs_deactivate() {
    wp_clear_scheduled_hook( 'mata_gtfs_daily_import' );
}
register_deactivation_hook( MATA_GTFS_PLUGIN_FILE, 'mata_gtfs_deactivate' );

/**
 * Check for database upgrades on admin_init.
 */
add_action( 'admin_init', array( 'MATA_GTFS_Database', 'maybe_upgrade' ) );

/**
 * Daily cron import handler.
 */
add_action( 'mata_gtfs_daily_import', function () {
    $feed_url = get_option( 'mata_gtfs_feed_url', 'https://gtfs.mata.cadavl.com/MATA/GTFS/GTFS_MATA.zip' );
    $importer = new MATA_GTFS_Importer();
    $result   = $importer->import( $feed_url );

    if ( is_wp_error( $result ) ) {
        error_log( 'MATA GTFS cron import failed: ' . $result->get_error_message() );
    }
} );

/**
 * Initialize REST API and admin.
 */
new MATA_GTFS_REST_API();
new MATA_GTFS_Admin();

/**
 * Register the Gutenberg block and enqueue assets.
 */
add_action( 'init', function () {
    $editor_asset = array(
        'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor' ),
        'version'      => MATA_GTFS_VERSION,
    );

    wp_register_script(
        'mata-gtfs-editor',
        MATA_GTFS_PLUGIN_URL . 'editor.js',
        $editor_asset['dependencies'],
        $editor_asset['version'],
        true
    );

    wp_register_script(
        'mata-gtfs-view',
        MATA_GTFS_PLUGIN_URL . 'view.js',
        array(),
        MATA_GTFS_VERSION,
        true
    );

    wp_register_style(
        'mata-gtfs-style',
        MATA_GTFS_PLUGIN_URL . 'style.css',
        array(),
        MATA_GTFS_VERSION
    );

    register_block_type( 'mata/timetable-viewer', array(
        'editor_script'   => 'mata-gtfs-editor',
        'view_script'     => 'mata-gtfs-view',
        'style'           => 'mata-gtfs-style',
        'attributes'      => array(
            'defaultRoute' => array(
                'type'    => 'string',
                'default' => '',
            ),
            'filterAgency' => array(
                'type'    => 'string',
                'default' => '',
            ),
        ),
        'render_callback' => 'mata_gtfs_render_block',
    ) );
} );

/**
 * Localize the frontend script with REST API URL and nonce.
 */
add_action( 'wp_enqueue_scripts', function () {
    if ( wp_script_is( 'mata-gtfs-view', 'enqueued' ) || wp_script_is( 'mata-gtfs-view', 'registered' ) ) {
        wp_localize_script( 'mata-gtfs-view', 'mataGtfs', array(
            'restUrl' => esc_url_raw( rest_url( 'mata/v1/' ) ),
            'nonce'   => wp_create_nonce( 'wp_rest' ),
        ) );
    }
} );

/**
 * Dynamic block render callback.
 *
 * @param array $attributes Block attributes.
 * @return string HTML output.
 */
function mata_gtfs_render_block( $attributes ) {
    $default_route  = ! empty( $attributes['defaultRoute'] ) ? esc_attr( $attributes['defaultRoute'] ) : '';
    $filter_agency  = ! empty( $attributes['filterAgency'] ) ? esc_attr( $attributes['filterAgency'] ) : '';

    $html  = '<div class="mata-gtfs-timetable"';
    if ( $default_route ) {
        $html .= ' data-default-route="' . $default_route . '"';
    }
    if ( $filter_agency ) {
        $html .= ' data-filter-agency="' . $filter_agency . '"';
    }
    $html .= '>';
    $html .= '<div class="mata-gtfs-timetable__controls">';
    $html .= '<div class="mata-gtfs-timetable__dropdown" role="combobox" aria-expanded="false" aria-haspopup="listbox" aria-label="' . esc_attr__( 'Select route', 'mata-gtfs' ) . '">';
    $html .= '<button type="button" class="mata-gtfs-timetable__dropdown-trigger">';
    $html .= '<span class="mata-gtfs-timetable__dropdown-label">' . esc_html__( 'Loading routes…', 'mata-gtfs' ) . '</span>';
    $html .= '<span class="mata-gtfs-timetable__dropdown-arrow" aria-hidden="true">&#9662;</span>';
    $html .= '</button>';
    $html .= '<ul class="mata-gtfs-timetable__dropdown-list" role="listbox" tabindex="-1"></ul>';
    $html .= '</div>';
    $html .= '<input type="date" class="mata-gtfs-timetable__date-input" aria-label="' . esc_attr__( 'Select date', 'mata-gtfs' ) . '">';
    $html .= '</div>';
    $html .= '<div class="mata-gtfs-timetable__tables"></div>';
    $html .= '<div class="mata-gtfs-timetable__message" style="display:none;"></div>';
    $html .= '</div>';

    return $html;
}
