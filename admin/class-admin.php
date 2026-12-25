<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Admin
 * Admin settings page, enqueue scripts.
 */
class CashFlow_Admin {

    public function __construct() {
        add_action( 'admin_menu',            [ $this, 'add_menu'          ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets'    ] );
        add_action( 'admin_notices',         [ $this, 'show_notices'      ] );
        add_action( 'wp_ajax_cashflow_get_sync_log',        [ $this, 'ajax_get_sync_log'        ] );
        add_action( 'wp_ajax_cashflow_disconnect',          [ $this, 'ajax_disconnect'          ] );
    }

    public function add_menu() {
        add_menu_page(
            'CashFlow Sync',
            'CashFlow Sync',
            'manage_woocommerce',
            'cashflow-sync',
            [ $this, 'render_page' ],
            // Base64 SVG (not a PNG URL) so WP-admin sizes it to 20px like every
            // other menu icon — a raw PNG rendered oversized. Same CashFlow mark.
            'data:image/svg+xml;base64,' . base64_encode( cf_logo( 20, false, '#a7aaad' ) ),
            58
        );
    }

    public function enqueue_assets( $hook ) {
        if ( strpos( $hook, 'cashflow-sync' ) === false ) return;
        wp_enqueue_style(  'cashflow-admin', CASHFLOW_PLUGIN_URL . 'assets/admin.css', [], CASHFLOW_VERSION );
        wp_enqueue_script( 'cashflow-admin', CASHFLOW_PLUGIN_URL . 'assets/admin.js',  [ 'jquery' ], CASHFLOW_VERSION, true );
        // ajaxUrl + nonce ONLY — this array is printed into the page HTML.
        // Never localize CashFlow_Plugin::get_settings() wholesale, or the
        // connection secret option (cashflow_connection_secret, set separately
        // by /configure): either could carry a sensitive value later. The
        // settings page renders its own values server-side in admin/views/settings.php.
        wp_localize_script( 'cashflow-admin', 'cashflowAdmin', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'cashflow_nonce' ),
        ] );
    }

    public function show_notices() {
        if ( get_transient( 'cashflow_activated' ) ) {
            delete_transient( 'cashflow_activated' );
            $settings = CashFlow_Plugin::get_settings();
            echo '<div class="notice notice-success is-dismissible"><p>';
            if ( ! empty( $settings['connected'] ) ) {
                echo '<strong>CashFlow Sync</strong> is active.';
            } else {
                $url = admin_url( 'admin.php?page=cashflow-sync' );
                printf( '<strong>CashFlow Sync</strong> is active. <a href="%s">Connect your store</a>', esc_url( $url ) );
            }
            echo '</p></div>';
        }
    }

    public function ajax_get_sync_log() {
        check_ajax_referer( 'cashflow_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied' ] );
        }
        global $wpdb;
        $logs = $wpdb->get_results(
            // The column is in the database server's own time zone; this is the real moment.
            "SELECT *, UNIX_TIMESTAMP( created_at ) AS happened FROM {$wpdb->prefix}cashflow_sync_log ORDER BY created_at DESC LIMIT 50"
        );
        if ( $wpdb->last_error ) {
            wp_send_json_error( [ 'message' => 'The activity list could not be read from the database.' ] );
        }
        wp_send_json_success( [ 'logs' => array_map( [ __CLASS__, 'log_row' ], (array) $logs ) ] );
    }

    const LOG_EVENTS = [
        'order_status_updated' => 'Order status changed',
        'stock_updated'        => 'Stock changed',
        'courier_meta_updated' => 'Courier details saved',
        'orders_sent'          => 'Orders sent to CashFlow',
        'sync_pull_poll'       => 'Check for order changes',
        'sync_pull_apply'      => 'Order change from CashFlow',
        'sync_pull_command'    => 'New order from CashFlow',
        'sync_pull_ack'        => 'Reply to CashFlow',
        'catalog'              => 'Products sent to CashFlow',
        'advance_add'          => 'Advance payment added',
        'advance_edit'         => 'Advance payment changed',
        'advance_delete'       => 'Advance payment deleted',
        'configure'            => 'Connection set up',
        'disconnect'           => 'Disconnected',
        'api_base'             => 'CashFlow address',
    ];

    /** One activity row in the owner's words. An event with no words here is shown as it was stored. */
    public static function log_row( $row ) {
        $id = (int) $row->object_id;
        return [
            'event'   => self::LOG_EVENTS[ $row->event_type ] ?? $row->event_type,
            'item'    => $id > 0 ? ucfirst( $row->object_type ) . ' #' . $id : '',
            'ok'      => 'success' === $row->status,
            'message' => (string) $row->message,
            'time'    => self::store_time( '@' . (int) $row->happened ),
        ];
    }

    /** A UTC moment in the store's own time and format. */
    public static function store_time( $when ) {
        $ts = $when ? strtotime( preg_match( '/^@|[zZ]$|[+-]\d\d:?\d\d$/', $when ) ? $when : $when . ' UTC' ) : false;
        return $ts ? wp_date( get_option( 'date_format', 'j M Y' ) . ' ' . get_option( 'time_format', 'g:i a' ), $ts ) : 'Not yet';
    }

    /** Both jobs run every minute, so a quarter of an hour of silence is a fault, not a delay. */
    const LATE_AFTER = 900;

    /** One plain line: is CashFlow's order work reaching this shop? */
    public static function orders_health( $pull ) {
        if ( ! $pull['available'] ) {
            return self::health( 'failed', 'Not working', 'Order changes made in CashFlow do not reach this shop, because a part of WooCommerce is missing. Check that WooCommerce is active and up to date.' );
        }
        if ( ! $pull['last_poll_at'] ) {
            return self::health( 'pending', 'Starting', 'The first check has not run yet. It should run within a few minutes.' );
        }
        $when = self::store_time( $pull['last_poll_at'] );
        if ( ! $pull['scheduled'] || time() - strtotime( $pull['last_poll_at'] ) > self::LATE_AFTER ) {
            return self::health( 'on_hold', 'Late', 'Last check: ' . $when . '. Order changes made in CashFlow are waiting. If no problem is listed below, ask your web host whether WordPress scheduled tasks (WP-Cron) are running.' );
        }
        return self::health( 'connected', 'Working', 'Last check: ' . $when . '.' );
    }

    public static function products_health( $cat ) {
        if ( ! $cat['available'] || ! $cat['table_ready'] || $cat['not_connected'] || $cat['site_refusal'] ) {
            return self::health( 'failed', 'Not working', 'Product changes are not reaching CashFlow. The reason is below.' );
        }
        if ( ! $cat['scheduled'] ) {
            return self::health( 'pending', 'Starting', 'The first send has not run yet. It should run within a few minutes.' );
        }
        if ( $cat['parked'] > 0 ) {
            return self::health( 'on_hold', 'Needs a look', 'Some products could not be sent. They are listed below.' );
        }
        return self::health( 'connected', 'Working', $cat['last_send_at'] ? 'Last sent: ' . self::store_time( $cat['last_send_at'] ) . '.' : 'No product changes to send yet.' );
    }

    private static function health( $status, $word, $text ) {
        return compact( 'status', 'word', 'text' );
    }

    // ── Disconnect (local-only; the backend owns the connection + WC keys) ──
    public function ajax_disconnect() {
        check_ajax_referer( 'cashflow_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( [ 'message' => 'Permission denied' ] );
        delete_option( 'cashflow_connection_secret' );
        delete_option( 'cashflow_order_prefix' );
        CashFlow_Plugin::save_settings( [ 'connected'=>false, 'store_id'=>'', 'org_id'=>'', 'connected_at'=>'', 'store_url'=>'' ] );
        CashFlow_Plugin::log( 'disconnect', 'store', 0, 'success', 'Local config cleared' );
        wp_send_json_success( [ 'message' => 'Disconnected. You can connect again from the Integrations page in CashFlow.' ] );
    }

    public function render_page() {
        require CASHFLOW_PLUGIN_DIR . 'admin/views/settings.php';
    }
}
