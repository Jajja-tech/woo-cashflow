<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Connection
 * The one answer to "is this shop connected to CashFlow?". The bar, the
 * settings page and /status all read it here.
 */
class CashFlow_Connection {

    const CONNECTED     = 'connected';
    const NOT_CONNECTED = 'not_connected';   // never set up, or disconnected
    const REFUSED       = 'refused';         // set up here, but CashFlow no longer accepts it

    /** Holds a fingerprint of the secret CashFlow refused, so a new connection is never judged by an old answer. */
    const REFUSED_OPTION = 'cashflow_connection_refused';
    /** Per person and per site: the state in which they closed the connect bar. */
    const DISMISSED_META = 'cashflow_bar_dismissed';

    public static function state() {
        $settings = CashFlow_Plugin::get_settings();
        $secret   = (string) get_option( 'cashflow_connection_secret', '' );
        if ( empty( $settings['connected'] ) || '' === $secret ) {
            return self::NOT_CONNECTED;
        }
        $refused = (string) get_option( self::REFUSED_OPTION, '' );
        return '' !== $refused && hash_equals( $refused, self::fingerprint( $secret ) ) ? self::REFUSED : self::CONNECTED;
    }

    /**
     * CashFlow answered a poll. Only a 401 says the connection is gone, and only
     * a good answer says it is back: no reply or a server error says neither.
     */
    public static function note_answer( array $res, $secret ) {
        if ( ! empty( $res['ok'] ) ) {
            if ( get_option( self::REFUSED_OPTION ) ) {
                self::settled();
            }
        } elseif ( 401 === (int) ( $res['status'] ?? 0 ) ) {
            update_option( self::REFUSED_OPTION, self::fingerprint( $secret ) );
        }
    }

    /** The shop is connected (again): if it is ever lost, everybody hears of it, also who closed the bar before. */
    public static function settled() {
        global $wpdb;
        delete_option( self::REFUSED_OPTION );
        delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . self::DISMISSED_META, '', true );
    }

    /**
     * The shop was just connected and its owner is watching: ask for work and
     * send the products now. The timers run only when somebody visits the shop,
     * which on a new shop can be a long wait.
     *
     * One extra run of each job goes into Action Scheduler, so its own locking
     * still holds, and WordPress is asked to work the queue off in a request of
     * its own. Where that request does not get through, the next visit does it.
     */
    public static function contact_now() {
        if ( ! function_exists( 'as_schedule_single_action' ) ) { return; }
        as_schedule_single_action( time(), CashFlow_Sync_Pull::TICK_HOOK, [], CashFlow_Sync_Pull::AS_GROUP );
        as_schedule_single_action( time(), CashFlow_Catalog::TICK_HOOK, [], CashFlow_Catalog::AS_GROUP, false, CashFlow_Catalog::AS_PRIORITY );
        wp_schedule_single_event( time(), 'action_scheduler_run_queue', [ 'CashFlow' ] );
        spawn_cron();
    }

    /** Opens the WooCommerce setup in CashFlow with this shop's address filled in. */
    public static function connect_url() {
        return 'https://app.cashflow.pk/integrations?connectShop=' . rawurlencode( CashFlow_Security::get_verified_site_url() );
    }

    private static function fingerprint( $secret ) {
        return hash( 'sha256', (string) $secret );
    }
}
