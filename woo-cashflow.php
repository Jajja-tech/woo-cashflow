<?php
/**
 * Plugin Name: CashFlow Sync
 * Plugin URI:  https://cashflow.pk
 * Description: Keeps your orders, products and courier details the same in WooCommerce and CashFlow.pk.
 * Version:     6.11.0
 * Update URI:  https://github.com/Jajja-tech/woo-cashflow
 * Author:      CashFlow.pk
 * Author URI:  https://cashflow.pk
 * License:     GPL v2 or later
 * Text Domain: cashflow-sync
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 6.0
 */

defined( 'ABSPATH' ) || exit;

// ── Constants ──────────────────────────────────────────────────────
define( 'CASHFLOW_VERSION',    '6.11.0' );
define( 'CASHFLOW_PLUGIN_FILE', __FILE__ );
define( 'CASHFLOW_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'CASHFLOW_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
// The backend's address is PUSHED by the backend itself (via /configure) and
// stored in the `cashflow_api_base` option. This constant is only the fallback
// for a plugin that has never been configured.
//
// WHY NOT A HARDCODED HOST: this used to be the raw Cloud Run URL
// (cashflow-backend-706502592250.asia-south1.run.app), which leaked the GCP
// project number into every merchant's WordPress install AND made run.app
// impossible to retire — a shipped plugin version calls whatever host was
// compiled into it. Replacing one literal with another just relocates that:
// the NEXT host change would again need a plugin release across the whole
// fleet, and merchants on older versions would keep calling the old host
// forever. Letting the backend declare its own address means a host move is a
// backend deploy, not a fleet migration. Precedent: the backend already writes
// its own URL into merchant stores as the webhook delivery_url.
define( 'CASHFLOW_API_BASE_DEFAULT', 'https://api.cashflow.pk' );
define( 'CASHFLOW_OPTION_KEY',  'cashflow_sync_v2' );

// ── HPOS (custom order tables) compatibility ───────────────────────
// Without this declaration WC marks the plugin incompatible on HPOS
// stores (the default since WC 8.2), and admins are blocked from
// enabling HPOS while the plugin is active.
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

// Important Files to Load Early (define helpers used by admin views + bootstrap)
require_once plugin_dir_path( __FILE__ ) . 'includes/class-prefix.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-icons.php';

// ── Auto-update from GitHub (Plugin Update Checker v5.7) ───────────
// Stores pull new versions straight from the public GitHub repo's `main`
// branch: bump the Version header above, merge to main, and every site
// sees the update in WP-admin (auto-checked ~twice daily). No wp.org.
$cf_puc_loader = plugin_dir_path( __FILE__ ) . 'includes/plugin-update-checker/plugin-update-checker.php';
if ( file_exists( $cf_puc_loader ) ) {
    require_once $cf_puc_loader;
    if ( class_exists( '\\YahnisElsts\\PluginUpdateChecker\\v5\\PucFactory' ) ) {
        try {
            $cf_update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
                'https://github.com/Jajja-tech/woo-cashflow/',
                __FILE__,          // main plugin file — PUC reads its Version header on the branch
                'woo-cashflow'     // plugin slug (must match the installed folder name)
            );
            // Stable releases live on `main`; PUC compares its Version header to the installed one.
            $cf_update_checker->setBranch( 'main' );
        } catch ( Throwable $e ) {
            error_log( '[CashFlow Sync] Update checker init failed: ' . $e->getMessage() );
        }
    }
}

// ── Red warning banner when a plugin update is pending ─────────────
// Reads WordPress's own update-plugins transient (populated by the update
// checker above), so it appears exactly when WP knows a newer version
// exists and disappears the moment the store updates. Warns admins that
// some sync features may misbehave until they're on the latest version.
add_action( 'admin_notices', 'cf_pending_update_notice' );
function cf_pending_update_notice() {
    if ( ! current_user_can( 'update_plugins' ) ) {
        return;
    }
    // Never render on WordPress's own update screens. Admin notices are emitted in
    // the admin header BEFORE the upgrader runs and clears the update_plugins
    // transient — so on update.php this banner is drawn from pre-update state and
    // lands directly above "Plugin updated successfully", inviting a second,
    // pointless click on "Update now". There is no ordering in which it is correct
    // here: re-reading the transient cannot help, because the upgrade has not run
    // yet at notice time. update-core.php is the bulk-update screen and already
    // lists this plugin natively, so the banner is redundant noise there too.
    $cf_pagenow = isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
    if ( in_array( $cf_pagenow, [ 'update.php', 'update-core.php' ], true ) ) {
        return;
    }
    $plugin_file = plugin_basename( CASHFLOW_PLUGIN_FILE );
    $updates     = get_site_transient( 'update_plugins' );
    if ( ! is_object( $updates ) || ! isset( $updates->response[ $plugin_file ]->new_version ) ) {
        return; // no update pending (isset is null-safe — no warnings on empty transient)
    }
    $new_version = $updates->response[ $plugin_file ]->new_version;
    $update_url  = wp_nonce_url(
        self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $plugin_file ) ),
        'upgrade-plugin_' . $plugin_file
    );
    ?>
    <div class="notice notice-error" style="border-left-color:#b32d2e;">
        <p style="font-size:14px; margin:0.7em 0;">
            <span class="dashicons dashicons-warning" style="color:#b32d2e; vertical-align:text-bottom;"></span>
            <strong style="color:#b32d2e;">CashFlow Sync update available (v<?php echo esc_html( $new_version ); ?>).</strong>
            Some sync features may stop working correctly until you update to the latest version.
            <a href="<?php echo esc_url( $update_url ); ?>" class="button button-primary" style="margin-left:8px;">Update now</a>
        </p>
    </div>
    <?php
}

// ── Activation / Deactivation ─────────────────────────────────────
register_activation_hook(   __FILE__, [ 'CashFlow_Plugin', 'activate'   ] );
register_deactivation_hook( __FILE__, [ 'CashFlow_Plugin', 'deactivate' ] );
add_action( 'plugins_loaded', [ 'CashFlow_Plugin', 'init' ] );

/**
 * Main plugin bootstrap
 */
class CashFlow_Plugin {

    private static $instance = null;

    public static function init() {
        try {
            if ( ! class_exists( 'WooCommerce' ) ) {
                add_action( 'admin_notices', [ __CLASS__, 'woo_missing_notice' ] );
                return;
            }
            if ( self::$instance === null ) {
                self::$instance = new self();
            }
            return self::$instance;
        } catch ( Throwable $e ) {
            error_log( '[CashFlow Sync] Init error: ' . $e->getMessage() );
        }
    }

    public function __construct() {
        try {
            // Load all files — explicit requires, no autoloader
            $files = [
                'admin/class-admin.php',
                'includes/class-security.php',
                'includes/class-badge.php',
                'includes/class-prefix.php',
                'includes/class-statuses.php',
                'includes/class-webhooks.php',
                'includes/class-sync.php',
                'includes/class-meta.php',
                'includes/class-advance.php',
                'includes/class-rest.php',
                // class-order-applier.php is deliberately NOT here — it
                // extends a WooCommerce REST controller and is lazy-loaded
                // by CashFlow_Sync_Pull once that parent is loadable.
                'includes/class-sync-pull.php',
                // The catalogue: product changes pushed to CashFlow by its own job.
                'includes/class-catalog.php',
                // Pictures CashFlow could not fetch, read from uploads and sent.
                'includes/class-media.php',
            ];
            foreach ( $files as $file ) {
                $path = CASHFLOW_PLUGIN_DIR . $file;
                if ( file_exists( $path ) ) {
                    require_once $path;
                } else {
                    // Log missing file but don't crash
                    error_log( '[CashFlow Sync] Missing file: ' . $path );
                }
            }

            self::remove_retired_settings();

            // Boot each module safely
            $modules = [
                'CashFlow_Badge',
                'CashFlow_Statuses',
                'CashFlow_Admin',
                'CashFlow_Webhooks',
                'CashFlow_Sync',
                'CashFlow_Meta',
                'CashFlow_Advance',
                'CashFlow_REST',
                'CashFlow_Sync_Pull',
                'CashFlow_Catalog',
                'CashFlow_Media',
            ];
            foreach ( $modules as $class ) {
                if ( class_exists( $class ) ) {
                    new $class();
                } else {
                    error_log( '[CashFlow Sync] Class not found: ' . $class );
                }
            }

        } catch ( Throwable $e ) {
            // Never crash the site — just log and disable gracefully
            error_log( '[CashFlow Sync] Fatal error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
            add_action( 'admin_notices', function() use ( $e ) {
                echo '<div class="error"><p><strong>CashFlow Sync</strong> encountered an error and has been disabled: ' . esc_html( $e->getMessage() ) . '. Please contact support.</p></div>';
            } );
        }
    }

    // ── Activation ─────────────────────────────────────────────────
    public static function activate() {
        global $wpdb;

        // Sync log table
        $table   = $wpdb->prefix . 'cashflow_sync_log';
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE IF NOT EXISTS $table (
            id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            event_type  VARCHAR(100) NOT NULL,
            object_type VARCHAR(50)  NOT NULL,
            object_id   BIGINT(20)   NOT NULL DEFAULT 0,
            status      VARCHAR(20)  NOT NULL DEFAULT 'success',
            message     TEXT,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_event   (event_type),
            KEY idx_object  (object_id),
            KEY idx_created (created_at)
        ) $charset;";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        cf_on_activation();

        set_transient( 'cashflow_activated', true, 30 );
    }

    public static function deactivate() {
        $settings = self::get_settings();
        // Webhooks stay — admin must explicitly disconnect
        // Just clear the cron jobs
        wp_clear_scheduled_hook( 'cashflow_push_order' );
        // Pull-sync recurring tick lives in Action Scheduler, not WP-cron.
        // Guarded: if WooCommerce (which bundles AS) is already gone at
        // deactivation time, there is nothing to unschedule anyway.
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( 'cashflow_sync_pull_tick' );
            // The catalogue job, in its own group. Its class is required here
            // because deactivation can run in a request whose plugins_loaded
            // never booted the modules.
            require_once CASHFLOW_PLUGIN_DIR . 'includes/class-catalog.php';
            as_unschedule_all_actions( CashFlow_Catalog::TICK_HOOK, [], CashFlow_Catalog::AS_GROUP );
            require_once CASHFLOW_PLUGIN_DIR . 'includes/class-media.php';
            as_unschedule_all_actions( CashFlow_Media::TICK_HOOK, [], CashFlow_Media::AS_GROUP );
            as_unschedule_all_actions( CashFlow_Media::FOLLOW_HOOK, [], CashFlow_Media::AS_GROUP );
        }
    }

    public static function woo_missing_notice() {
        echo '<div class="error"><p><strong>CashFlow Sync</strong> requires WooCommerce to be active.</p></div>';
    }

    // ── Settings ───────────────────────────────────────────────────
    public static function get_settings() {
        return wp_parse_args( get_option( CASHFLOW_OPTION_KEY, [] ), [
            'store_id'          => '',
            'org_id'            => '',
            'connected'         => false,
            'connected_at'      => '',
            'store_url'         => '',
        ] );
    }

    /** The two old Sync Settings switches, which nothing ever read. */
    const RETIRED_SETTINGS = [ 'sync_courier_meta', 'bidirectional' ];

    /**
     * Drops what older versions stored for them. Runs on every boot, like the
     * catalogue table upgrade, because an auto-update never fires the
     * activation hook. It writes only while there is something to remove.
     */
    public static function remove_retired_settings() {
        $stored = get_option( CASHFLOW_OPTION_KEY, [] );
        if ( ! is_array( $stored ) ) { return; }
        $kept = array_diff_key( $stored, array_flip( self::RETIRED_SETTINGS ) );
        if ( count( $kept ) !== count( $stored ) ) {
            update_option( CASHFLOW_OPTION_KEY, $kept );
        }
    }

    public static function save_settings( $data ) {
        $settings = self::get_settings();
        update_option( CASHFLOW_OPTION_KEY, array_merge( $settings, $data ) );
    }

    // ── Backend base URL ────────────────────────────────────────────
    // A stored value is only honoured if it is a syntactically valid https
    // origin. Anything else — empty, http, garbage, a host-less string — falls
    // back to the compiled default and SAYS SO in the sync log, rather than
    // building a request against an empty host that would fail with a useless
    // error (Golden Rule #6: never a silent fallback).
    //
    // https is required, not preferred: this request carries the connection
    // secret in an Authorization header.
    public static function is_valid_api_base( $url ) {
        if ( ! is_string( $url ) || $url === '' ) { return false; }
        $parts = wp_parse_url( $url );
        if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) { return false; }
        return strtolower( $parts['scheme'] ) === 'https';
    }

    public static function api_base() {
        $stored = get_option( 'cashflow_api_base', '' );
        if ( self::is_valid_api_base( $stored ) ) {
            return untrailingslashit( $stored );
        }
        if ( $stored !== '' ) {
            // Stored but unusable — loud, not silent. A merchant seeing calls go
            // to the default while an override is set needs to know why.
            self::log( 'api_base', 'store', 0, 'error',
                'Stored cashflow_api_base is not a valid https origin; using the default' );
        }
        return untrailingslashit( CASHFLOW_API_BASE_DEFAULT );
    }

    // ── CashFlow API request ────────────────────────────────────────
    public static function api_request( $endpoint, $method = 'GET', $body = null, $token = null, $timeout = 30 ) {
        if ( ! $token ) {
            return [ 'ok' => false, 'error' => 'missing auth token', 'status' => 0, 'data' => null ];
        }

        $args = [
            'method'  => $method,
            'headers' => [
                'Content-Type'        => 'application/json',
                'Authorization'       => 'Bearer ' . $token,
                'X-CashFlow-Site'     => get_site_url(),
                'X-Plugin-Version'    => CASHFLOW_VERSION,
            ],
            // Never 0: WordPress reads a zero timeout as "wait forever", and a
            // request that never returns holds the whole Action Scheduler batch.
            'timeout'    => max( 1, (int) $timeout ),
            'sslverify'  => true,
        ];

        if ( is_string( $body ) ) {
            // Already encoded by the caller. The catalogue measures its body in
            // BYTES against a cap below the server's JSON limit and encodes it
            // with JSON_INVALID_UTF8_SUBSTITUTE; re-encoding here would send a
            // JSON string instead of the object, and different bytes than it
            // measured.
            $args['body'] = $body;
        } elseif ( $body ) {
            $args['body'] = wp_json_encode( $body );
        }

        $response = wp_remote_request( self::api_base() . $endpoint, $args );

        if ( is_wp_error( $response ) ) {
            return [ 'ok' => false, 'error' => $response->get_error_message(), 'status' => 0, 'data' => null ];
        }

        $code = wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        return [
            'ok'     => $code >= 200 && $code < 300,
            'status' => $code,
            'data'   => $data,
        ];
    }

    // ── Sync log ───────────────────────────────────────────────────
    public static function log( $event_type, $object_type, $object_id, $status = 'success', $message = '' ) {
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'cashflow_sync_log',
            compact( 'event_type', 'object_type', 'object_id', 'status', 'message' ),
            [ '%s', '%s', '%d', '%s', '%s' ]
        );
    }
}
