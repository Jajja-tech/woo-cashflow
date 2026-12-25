<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Orders
 *
 * Brings this shop's orders and delivery methods to CashFlow. Hosts refuse
 * requests from CashFlow's server, so the shop always speaks first.
 *
 * WooCommerce announces a new order once, by webhook. If CashFlow is not
 * reachable at that moment, that announcement is lost. Two things find it:
 *   1. The one minute poll names the newest orders, and CashFlow answers with
 *      the ones it does not have.
 *   2. Once an hour CashFlow asks for the whole list of recent orders, or for
 *      every order when a person asks for the first import. That list goes page
 *      by page in its own job, so it never holds up the poll.
 *
 * The other side of the contract is cashflow-backend/src/orderSync/shopOrders.js
 * and cashflow-backend/src/integrations/shippingMethods.service.js.
 */
class CashFlow_Orders {

    const CHECK_HOOK  = 'cashflow_orders_check';
    const AS_GROUP    = 'cashflow-orders';
    // After the order poll (10) and before the catalogue (20).
    const AS_PRIORITY = 15;

    const EP_ORDERS  = '/plugin/orders';
    const EP_LIST    = '/plugin/orders/list';
    const EP_METHODS = '/plugin/shipping-methods';

    const RECENT = 50;      // CashFlow takes at most 100
    const PAGE   = 500;     // order numbers on one page; CashFlow takes at most 1000
    const BATCH  = 25;      // orders in one request; CashFlow takes at most 100
    // CashFlow reads a body of at most 4 MB. A batch closes at half of that,
    // and an order over the second limit is named instead of sent.
    const BATCH_BYTES = 2097152;
    const MAX_BYTES   = 3670016;
    // A new order is saved first and its products a moment later. Until it is
    // this old it is not looked at, or it could be copied without its products.
    const SETTLE_SECONDS = 60;
    // No new request is started after this. The rest follows in the next run.
    const BUDGET_SECONDS = 20;

    // A fingerprint of the newest orders that CashFlow, on this connection, has
    // answered with "I have them all".
    const KNOWN_OPTION = 'cashflow_orders_known';

    /** Test seam. Null = the real clock. */
    public static $clock = null;

    public function __construct() {
        add_action( self::CHECK_HOOK, [ $this, 'check' ] );
    }

    private static function now() {
        return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
    }

    private static function say( $status, $message, $order_id = 0 ) {
        CashFlow_Plugin::log( 'orders_sent', $order_id ? 'order' : 'store', $order_id, $status, $message );
    }

    // ── The poll ────────────────────────────────────────────────────

    /**
     * The newest orders, for the poll. Null when CashFlow already has all of
     * them, or when they could not be read.
     */
    public static function recent( $secret ) {
        try {
            $ids = self::ids( [ 'order' => 'DESC', 'limit' => self::RECENT ] );
        } catch ( Throwable $e ) {
            self::say( 'error', 'Could not read the newest orders: ' . $e->getMessage() );
            return null;
        }
        return $ids && self::fingerprint( $ids, $secret ) !== get_option( self::KNOWN_OPTION, '' ) ? $ids : null;
    }

    private static function fingerprint( array $ids, $secret ) {
        return md5( $secret . '|' . implode( ',', $ids ) );
    }

    /**
     * What the poll answered. Runs after the order edits, so nothing here can
     * delay them.
     *
     * @param array      $reply  the body of the poll's answer
     * @param array|null $recent what recent() gave to that poll
     */
    public static function after_poll( array $reply, $recent, $secret ) {
        if ( isset( $reply['order_prefix'] ) && is_string( $reply['order_prefix'] ) ) {
            self::save_prefix( $reply['order_prefix'] );
        }
        if ( isset( $reply['orders_wanted'] ) && is_array( $reply['orders_wanted'] ) && null !== $recent ) {
            if ( [] === $reply['orders_wanted'] ) {
                update_option( self::KNOWN_OPTION, self::fingerprint( $recent, $secret ), false );
            } else {
                try {
                    self::send( $reply['orders_wanted'], $secret, self::now() + self::BUDGET_SECONDS );
                } catch ( Throwable $e ) {
                    // The next poll names them again.
                    self::say( 'error', 'New orders were not sent: ' . $e->getMessage() );
                }
            }
        }
        if ( ! empty( $reply['shipping_methods_wanted'] ) ) {
            self::send_shipping_methods( $secret );
        }
        if ( isset( $reply['order_list'] ) && is_array( $reply['order_list'] ) ) {
            // Pending or running: that job goes on by itself.
            if ( ! as_next_scheduled_action( self::CHECK_HOOK, null, self::AS_GROUP ) ) {
                self::schedule_check( $reply['order_list'] );
            }
        }
    }

    /** The prefix belongs to CashFlow. Empty means: use this site's own. */
    private static function save_prefix( $prefix ) {
        $prefix = sanitize_text_field( $prefix );
        if ( $prefix === get_option( 'cashflow_order_prefix', '' ) ) { return; }
        if ( '' !== $prefix ) { update_option( 'cashflow_order_prefix', $prefix ); }
        else { delete_option( 'cashflow_order_prefix' ); }
        self::say( 'success', '' !== $prefix ? 'The order number prefix is now ' . $prefix : 'CashFlow no longer sets an order number prefix' );
    }

    // ── The list, page by page ──────────────────────────────────────

    private static function schedule_check( array $list ) {
        as_schedule_single_action( time(), self::CHECK_HOOK, [ $list ], self::AS_GROUP, false, self::AS_PRIORITY );
    }

    /**
     * One run of the check: { check_id, after_id, since }. It never throws.
     * When it cannot go on it stops, and the next poll says where to continue.
     */
    public function check( $list = [] ) {
        try {
            $secret = get_option( 'cashflow_connection_secret', '' );
            if ( empty( $secret ) || ! is_array( $list ) || empty( $list['check_id'] ) ) { return; }
            $rest = self::run_check( $list, $secret );
            if ( null !== $rest ) { self::schedule_check( $rest ); }
        } catch ( Throwable $e ) {
            self::say( 'error', 'The order check stopped: ' . $e->getMessage() );
        }
    }

    /** @return array|null where the next run goes on, or null when there is none */
    private static function run_check( array $list, $secret ) {
        $until = self::now() + self::BUDGET_SECONDS;
        $since = empty( $list['since'] ) ? null : strtotime( (string) $list['since'] );
        if ( false === $since ) { throw new RuntimeException( 'CashFlow asked for orders since an unreadable date' ); }
        $list['after_id'] = isset( $list['after_id'] ) ? (int) $list['after_id'] : 0;
        $sent = null;

        while ( self::now() < $until ) {
            $ids  = self::ids( [ 'after' => $list['after_id'], 'since' => $since, 'order' => 'ASC', 'limit' => self::PAGE + 1 ] );
            $more = count( $ids ) > self::PAGE;
            $ids  = array_slice( $ids, 0, self::PAGE );
            $page = [
                'check_id' => (string) $list['check_id'],
                'after_id' => $list['after_id'],
                'ids'      => $ids,
                'last_id'  => $ids ? end( $ids ) : $list['after_id'],
                'more'     => $more,
            ];
            if ( 0 === $list['after_id'] ) {
                $page['total'] = $more ? self::count_since( $since ) : count( $ids );
            }
            $answer = self::post( self::EP_LIST, wp_json_encode( $page ), $secret );
            $state  = $answer['state'] ?? '';

            if ( 'send' === $state && ! empty( $answer['missing'] ) && is_array( $answer['missing'] ) ) {
                // Every order that is sent comes in or is refused, so the same
                // page cannot ask for the same ones twice.
                if ( $sent === $answer['missing'] ) {
                    throw new RuntimeException( 'CashFlow keeps asking for the same ' . count( $sent ) . ' orders' );
                }
                $sent = $answer['missing'];
                if ( ! self::send( $sent, $secret, $until ) ) { return $list; }
            } elseif ( 'next' === $state && isset( $answer['after_id'] ) && (int) $answer['after_id'] > $list['after_id'] ) {
                $list['after_id'] = (int) $answer['after_id'];
                $sent = null;
            } elseif ( 'done' === $state || 'stale' === $state ) {
                return null;
            } else {
                throw new RuntimeException( 'CashFlow gave an answer this version does not know' );
            }
        }
        return $list;
    }

    // ── Sending orders ──────────────────────────────────────────────

    /**
     * Send these orders whole, in batches. An order that cannot be read is
     * named with the reason, so CashFlow can show it instead of asking forever.
     *
     * @return bool false when the time ran out before all were sent
     */
    private static function send( array $ids, $secret, $until ) {
        $orders = []; $unreadable = []; $bytes = 0;
        $flush = function () use ( &$orders, &$unreadable, &$bytes, $secret ) {
            if ( ! $orders && ! $unreadable ) { return; }
            $answer = self::post( self::EP_ORDERS,
                '{"orders":[' . implode( ',', $orders ) . '],"unreadable":' . wp_json_encode( $unreadable, JSON_INVALID_UTF8_SUBSTITUTE ) . '}', $secret );
            if ( ! empty( $answer['added'] ) ) {
                self::say( 'success', (int) $answer['added'] . ' orders that CashFlow did not have were sent' );
            }
            foreach ( isset( $answer['refused'] ) && is_array( $answer['refused'] ) ? $answer['refused'] : [] as $r ) {
                self::say( 'error', 'CashFlow did not take this order: ' . ( $r['reason'] ?? 'no reason given' ), (int) ( $r['external_id'] ?? 0 ) );
            }
            $orders = []; $unreadable = []; $bytes = 0;
        };

        foreach ( $ids as $id ) {
            if ( self::now() >= $until ) {
                $flush();
                return false;
            }
            $one = self::read( (int) $id );
            if ( is_array( $one ) ) {
                $unreadable[] = [ 'id' => (string) (int) $id ] + $one;
            } else {
                if ( $orders && $bytes + strlen( $one ) > self::BATCH_BYTES ) { $flush(); }
                $orders[] = $one;
                $bytes   += strlen( $one );
            }
            if ( count( $orders ) + count( $unreadable ) >= self::BATCH ) { $flush(); }
        }
        $flush();
        return true;
    }

    /** @return string|array the order as JSON, or { gone, error } */
    private static function read( $id ) {
        try {
            $order = wc_get_order( $id );
            // instanceof also leaves out refunds, which wc_get_order can return.
            if ( ! $order instanceof WC_Order ) { return [ 'gone' => true, 'error' => 'This order is not in WooCommerce' ]; }
            $applier = CashFlow_Sync_Pull::get_applier();
            if ( ! $applier ) { return [ 'gone' => false, 'error' => 'WooCommerce REST controllers unavailable' ]; }
            $json = wp_json_encode( $applier->serialize( $order ), JSON_INVALID_UTF8_SUBSTITUTE );
            if ( false === $json ) { return [ 'gone' => false, 'error' => 'It could not be written as JSON: ' . json_last_error_msg() ]; }
            if ( strlen( $json ) > self::MAX_BYTES ) {
                return [ 'gone' => false, 'error' => 'It is too large to send (' . strlen( $json ) . ' bytes)' ];
            }
            return $json;
        } catch ( Throwable $e ) {
            return [ 'gone' => false, 'error' => $e->getMessage() ];
        }
    }

    /** @return array the answer's body. Throws when CashFlow did not take it. */
    private static function post( $endpoint, $json, $secret ) {
        $res = CashFlow_Plugin::api_request( $endpoint, 'POST', $json, $secret );
        if ( empty( $res['ok'] ) ) { throw new RuntimeException( CashFlow_Sync_Pull::describe_failure( $res ) ); }
        return is_array( $res['data'] ) ? $res['data'] : [];
    }

    // ── Delivery methods ────────────────────────────────────────────

    private static function send_shipping_methods( $secret ) {
        try {
            self::post( self::EP_METHODS, wp_json_encode( [ 'methods' => self::shipping_methods() ], JSON_INVALID_UTF8_SUBSTITUTE ), $secret );
        } catch ( Throwable $e ) {
            self::say( 'error', 'The delivery methods were not sent: ' . $e->getMessage() );
        }
    }

    /** The methods of every delivery zone. A shop without any gets the kinds WooCommerce offers. */
    private static function shipping_methods() {
        $out = [];
        // Zone 0 is "everywhere else", which get_zones() leaves out.
        foreach ( array_merge( array_column( WC_Shipping_Zones::get_zones(), 'zone_id' ), [ 0 ] ) as $zone_id ) {
            $zone = WC_Shipping_Zones::get_zone( $zone_id );
            foreach ( $zone ? $zone->get_shipping_methods() : [] as $m ) {
                $out[] = [
                    'method_id'   => (string) $m->id,
                    'instance_id' => (int) $m->get_instance_id(),
                    'title'       => (string) $m->get_title(),
                    'cost'        => (string) $m->get_option( 'cost', '' ),
                ];
            }
        }
        if ( $out ) { return $out; }
        foreach ( WC()->shipping()->load_shipping_methods() as $m ) {
            $out[] = [ 'method_id' => (string) $m->id, 'instance_id' => null, 'title' => (string) $m->get_method_title(), 'cost' => '' ];
        }
        return $out;
    }

    // ── Reading order numbers ───────────────────────────────────────

    /**
     * Straight from the table that holds this shop's orders. wc_get_orders()
     * pages by offset, so an order placed during the check would push another
     * one off the page that is read next.
     */
    private static function where( $since, $after = 0 ) {
        global $wpdb;
        $hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        [ $table, $id, $type, $status, $date ] = $hpos
            ? [ $wpdb->prefix . 'wc_orders', 'id', 'type', 'status', 'date_created_gmt' ]
            : [ $wpdb->posts, 'ID', 'post_type', 'post_status', 'post_date_gmt' ];
        $sql  = "FROM $table WHERE $type = 'shop_order' AND $status NOT IN ('auto-draft', 'draft', 'new', 'trash', 'checkout-draft', 'wc-checkout-draft')"
            . " AND $id > %d AND ($date IS NULL OR $date <= %s)";
        $args = [ (int) $after, gmdate( 'Y-m-d H:i:s', (int) self::now() - self::SETTLE_SECONDS ) ];
        if ( null !== $since ) {
            $sql   .= " AND $date >= %s";
            $args[] = gmdate( 'Y-m-d H:i:s', $since );
        }
        return [ $id, $sql, $args ];
    }

    /** @return string[] order numbers. Throws when the database did not answer: no answer is not "no orders". */
    private static function ids( array $q ) {
        global $wpdb;
        [ $id, $sql, $args ] = self::where( $q['since'] ?? null, $q['after'] ?? 0 );
        $args[] = (int) $q['limit'];
        $rows   = $wpdb->get_col( $wpdb->prepare( "SELECT $id $sql ORDER BY $id {$q['order']} LIMIT %d", $args ) );
        self::must_have_answered();
        return array_map( 'strval', $rows );
    }

    private static function count_since( $since ) {
        global $wpdb;
        [ , $sql, $args ] = self::where( $since );
        $n = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $sql", $args ) );
        self::must_have_answered();
        return (int) $n;
    }

    private static function must_have_answered() {
        global $wpdb;
        if ( '' !== (string) $wpdb->last_error ) { throw new RuntimeException( 'the database did not answer: ' . $wpdb->last_error ); }
    }
}
