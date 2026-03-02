<?php
/**
 * Admin settings page for GTFS Timetable.
 *
 * Provides a Settings > GTFS Timetable page with:
 * - Feed URL configuration
 * - Import Now button (AJAX with nonce verification)
 * - Last import status display
 * - Cron schedule status
 */

defined( 'ABSPATH' ) || exit;

class MATA_GTFS_Admin {

    /**
     * Default GTFS feed URL.
     */
    const DEFAULT_FEED_URL = 'https://gtfs.mata.cadavl.com/MATA/GTFS/GTFS_MATA.zip';

    /**
     * Constructor. Registers admin hooks.
     */
    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'wp_ajax_mata_gtfs_import', array( $this, 'ajax_import' ) );
    }

    /**
     * Add the settings page under Settings menu.
     */
    public function add_settings_page() {
        add_options_page(
            __( 'GTFS Timetable', 'mata-gtfs' ),
            __( 'GTFS Timetable', 'mata-gtfs' ),
            'manage_options',
            'mata-gtfs-timetable',
            array( $this, 'render_settings_page' )
        );
    }

    /**
     * Register the feed URL setting.
     */
    public function register_settings() {
        register_setting( 'mata_gtfs_settings', 'mata_gtfs_feed_url', array(
            'type'              => 'string',
            'sanitize_callback' => 'esc_url_raw',
            'default'           => self::DEFAULT_FEED_URL,
        ) );
    }

    /**
     * Render the settings page.
     */
    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to access this page.', 'mata-gtfs' ) );
        }

        $feed_url = get_option( 'mata_gtfs_feed_url', self::DEFAULT_FEED_URL );
        $status   = MATA_GTFS_Importer::get_last_import_status();
        $next_run = wp_next_scheduled( 'mata_gtfs_daily_import' );
        $nonce    = wp_create_nonce( 'mata_gtfs_import_nonce' );

        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'GTFS Timetable Settings', 'mata-gtfs' ); ?></h1>

            <?php settings_errors(); ?>

            <form method="post" action="options.php">
                <?php settings_fields( 'mata_gtfs_settings' ); ?>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <label for="mata_gtfs_feed_url"><?php esc_html_e( 'GTFS Feed URL', 'mata-gtfs' ); ?></label>
                        </th>
                        <td>
                            <input type="url" id="mata_gtfs_feed_url" name="mata_gtfs_feed_url"
                                   value="<?php echo esc_attr( $feed_url ); ?>" class="regular-text">
                            <p class="description">
                                <?php esc_html_e( 'URL of the GTFS zip file. Updated daily by the transit agency.', 'mata-gtfs' ); ?>
                            </p>
                        </td>
                    </tr>
                </table>

                <?php submit_button( __( 'Save Settings', 'mata-gtfs' ) ); ?>
            </form>

            <hr>

            <h2><?php esc_html_e( 'GTFS Data Import', 'mata-gtfs' ); ?></h2>

            <p>
                <button type="button" id="mata-gtfs-import-btn" class="button button-primary"
                        data-nonce="<?php echo esc_attr( $nonce ); ?>">
                    <?php esc_html_e( 'Import Now', 'mata-gtfs' ); ?>
                </button>
                <span id="mata-gtfs-import-spinner" class="spinner" style="float: none;"></span>
            </p>
            <div id="mata-gtfs-import-result"></div>

            <h3><?php esc_html_e( 'Last Import', 'mata-gtfs' ); ?></h3>
            <?php if ( $status ) : ?>
                <table class="widefat fixed" style="max-width: 500px;">
                    <tr>
                        <th><?php esc_html_e( 'Timestamp', 'mata-gtfs' ); ?></th>
                        <td><?php echo esc_html( $status['timestamp'] ); ?></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Status', 'mata-gtfs' ); ?></th>
                        <td>
                            <?php if ( 'success' === $status['status'] ) : ?>
                                <span style="color: green; font-weight: bold;">&#10003; <?php esc_html_e( 'Success', 'mata-gtfs' ); ?></span>
                            <?php else : ?>
                                <span style="color: red; font-weight: bold;">&#10007; <?php esc_html_e( 'Failed', 'mata-gtfs' ); ?></span>
                                <?php if ( ! empty( $status['error'] ) ) : ?>
                                    <br><small><?php echo esc_html( $status['error'] ); ?></small>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php if ( ! empty( $status['row_counts'] ) ) : ?>
                        <?php foreach ( $status['row_counts'] as $table => $count ) : ?>
                            <tr>
                                <th><?php echo esc_html( ucfirst( str_replace( '_', ' ', $table ) ) ); ?></th>
                                <td><?php echo esc_html( number_format( $count ) ); ?> <?php esc_html_e( 'rows', 'mata-gtfs' ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </table>
            <?php else : ?>
                <p><em><?php esc_html_e( 'No import has been run yet.', 'mata-gtfs' ); ?></em></p>
            <?php endif; ?>

            <h3><?php esc_html_e( 'Automated Import', 'mata-gtfs' ); ?></h3>
            <?php if ( $next_run ) : ?>
                <p>
                    <?php
                    printf(
                        /* translators: %s: date and time of next scheduled import */
                        esc_html__( 'Next scheduled import: %s', 'mata-gtfs' ),
                        esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_run ), 'F j, Y g:i a' ) )
                    );
                    ?>
                </p>
            <?php else : ?>
                <p><em><?php esc_html_e( 'Daily import is not scheduled. Deactivate and reactivate the plugin to reschedule.', 'mata-gtfs' ); ?></em></p>
            <?php endif; ?>
        </div>

        <script>
        (function() {
            var btn = document.getElementById('mata-gtfs-import-btn');
            var spinner = document.getElementById('mata-gtfs-import-spinner');
            var result = document.getElementById('mata-gtfs-import-result');

            if (!btn) return;

            btn.addEventListener('click', function() {
                btn.disabled = true;
                spinner.classList.add('is-active');
                result.innerHTML = '';

                var data = new FormData();
                data.append('action', 'mata_gtfs_import');
                data.append('nonce', btn.getAttribute('data-nonce'));

                fetch(ajaxurl, {
                    method: 'POST',
                    body: data,
                    credentials: 'same-origin'
                })
                .then(function(response) { return response.json(); })
                .then(function(json) {
                    btn.disabled = false;
                    spinner.classList.remove('is-active');

                    if (json.success) {
                        var counts = json.data;
                        var html = '<div class="notice notice-success"><p><strong>Import successful!</strong></p><ul>';
                        for (var key in counts) {
                            html += '<li>' + key + ': ' + counts[key].toLocaleString() + ' rows</li>';
                        }
                        html += '</ul></div>';
                        result.innerHTML = html;
                    } else {
                        result.innerHTML = '<div class="notice notice-error"><p><strong>Import failed:</strong> ' +
                            (json.data || 'Unknown error') + '</p></div>';
                    }
                })
                .catch(function(err) {
                    btn.disabled = false;
                    spinner.classList.remove('is-active');
                    result.innerHTML = '<div class="notice notice-error"><p><strong>Import failed:</strong> ' +
                        err.message + '</p></div>';
                });
            });
        })();
        </script>
        <?php
    }

    /**
     * AJAX handler for the Import Now button.
     * Verifies nonce and capability before running import.
     */
    public function ajax_import() {
        check_ajax_referer( 'mata_gtfs_import_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'You do not have permission to import GTFS data.' );
        }

        $feed_url = get_option( 'mata_gtfs_feed_url', self::DEFAULT_FEED_URL );
        $importer = new MATA_GTFS_Importer();
        $result   = $importer->import( $feed_url );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success( $result );
    }
}
