<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Order_State: makes a WooCommerce order match what CashFlow says it
 * should be (order.state@1).
 *
 * Each order comes as one message with a version number:
 *
 *   { order_id, external_id, version, parts, base: { version, total, shipping } | null,
 *     want: { status, line_items?, remove_lines?, shipping_lines?, fee_lines?,
 *             coupon_lines?, payment_method?, billing?, shipping? } }
 *
 * `want` is an end state, not a list of steps, so receiving it twice changes
 * nothing. A key that is not there means "leave it alone"; an empty list means
 * "remove them". The versions only go up.
 *
 * What was done is written on the order itself, in the meta STATE_META:
 *
 *   v      the last version that is fully on the order
 *   money  { v, total, shipping } as CashFlow last left them
 *
 * The money goes in the same save as the change to it, so a run that was cut
 * off is simply repeated. Money that somebody else changed in WooCommerce is
 * never overwritten: that is a `conflict`, and a person decides.
 */
class CashFlow_Order_State {

    const STATE_META    = 'cashflow_state';
    const LINE_UID_META = '_cf_line_uid';   // CashFlow's own name of a line, until it knows WooCommerce's id

    /** Absorbs rounding in the numbers on their way here, never a real difference. */
    const SAME_MONEY = 0.01;

    /**
     * @param array $state One entry of the poll's `order_states`.
     * @return array { outcome: applied|already_applied|failed|conflict, error?, order? }
     */
    public static function apply( array $state ) {
        $id = isset( $state['external_id'] ) ? (int) $state['external_id'] : 0;
        if ( $id <= 0 || empty( $state['version'] ) || ! is_numeric( $state['version'] )
            || ! isset( $state['want'], $state['parts'] ) || ! is_array( $state['want'] ) || ! is_array( $state['parts'] ) ) {
            return self::failed( 'the message is incomplete: external_id, version, parts and want are required' );
        }
        $applier = CashFlow_Sync_Pull::get_applier();
        if ( ! $applier ) {
            return self::failed( 'WooCommerce REST controllers unavailable' );
        }

        // One run at a time per order. Two overlapping runs would both find a
        // new line missing, and both add it.
        $key  = 'order:' . $id;
        $lock = CashFlow_Order_Applier::acquire_lock( $key );
        if ( ! is_string( $lock ) ) {
            return self::failed( $lock['message'] );
        }
        try {
            return self::apply_locked( $state, $id, $applier, function () use ( $key, $lock ) {
                return CashFlow_Order_Applier::still_holds_lock( $key, $lock );
            } );
        } finally {
            CashFlow_Order_Applier::release_lock( $key, $lock );
        }
    }

    private static function apply_locked( array $state, $id, $applier, callable $still_ours ) {
        // instanceof also excludes refunds, which wc_get_order can return.
        $order = wc_get_order( $id );
        if ( ! $order instanceof WC_Order ) {
            return self::failed( 'order not found in WooCommerce' );
        }

        $done    = $order->get_meta( self::STATE_META );
        $done    = is_array( $done ) ? $done : [];
        $version = $state['version'];
        if ( isset( $done['v'] ) && $done['v'] >= $version ) {
            return [ 'outcome' => 'already_applied', 'order' => $applier->serialize( $order ) ];
        }

        $known   = isset( $done['money'] ) && is_array( $done['money'] ) ? $done['money'] : null;
        $changed = self::money_changed_here( $order, isset( $state['base'] ) ? $state['base'] : null, $known );
        if ( null !== $changed && in_array( 'edit', $state['parts'], true ) ) {
            return [ 'outcome' => 'conflict', 'error' => $changed ];
        }

        $body = self::request_body( $order, $state['want'] );
        if ( is_string( $body ) ) {
            return self::failed( $body );
        }

        // Written with the money, and again with the status. Money that is not
        // CashFlow's (only an address or a status was sent) is not claimed.
        $stamp = function ( $order, $complete ) use ( $done, $known, $changed, $version ) {
            $money = null === $changed
                ? [ 'v' => $version, 'total' => (float) $order->get_total(), 'shipping' => (float) $order->get_shipping_total() ]
                : $known;
            $order->update_meta_data( self::STATE_META, [
                'v'     => $complete ? $version : ( isset( $done['v'] ) ? $done['v'] : 0 ),
                'money' => $money,
            ] );
        };

        // An internal request, never sent over HTTP: a call from the site to
        // itself is what a host's bot protection can block.
        $request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $id );
        $request->set_body_params( $body );
        $applied = $applier->apply( $request, $stamp, $still_ours );
        if ( is_wp_error( $applied ) ) {
            // WooCommerce writes its messages for a web page: &quot;x&quot;.
            return self::failed( html_entity_decode( strip_tags( $applied->get_error_message() ), ENT_QUOTES, 'UTF-8' ) );
        }
        return [ 'outcome' => 'applied', 'order' => $applier->serialize( $applied ) ];
    }

    private static function failed( $why ) {
        return [ 'outcome' => 'failed', 'error' => $why ];
    }

    /**
     * Did somebody change this order's money in WooCommerce since CashFlow last
     * knew it? Compares the money and never the date: any plugin's save moves
     * the date, our own included.
     *
     * `base` is what CashFlow last saw. When a later version was already put on
     * this order (its answer got lost, or the run was cut off after the money),
     * our own note on the order is newer and counts instead.
     *
     * @return string|null What changed, or null.
     */
    private static function money_changed_here( $order, $base, $known ) {
        if ( ! is_array( $base ) ) { return null; }
        if ( $known && isset( $known['v'] ) && $known['v'] > ( isset( $base['version'] ) ? $base['version'] : 0 ) ) {
            $base = $known;
        }
        $live = [ 'total' => (float) $order->get_total(), 'shipping' => (float) $order->get_shipping_total() ];
        foreach ( $live as $what => $now ) {
            if ( isset( $base[ $what ] ) && is_numeric( $base[ $what ] ) && abs( $now - (float) $base[ $what ] ) >= self::SAME_MONEY ) {
                return 'shipping' === $what
                    ? 'the order shipping changed in WooCommerce after this edit was saved'
                    : 'the order total changed in WooCommerce after this edit was saved';
            }
        }
        return null;
    }

    /**
     * The REST body that turns the order into `want`: WooCommerce's own item
     * ids, and only what differs.
     *
     * @return array|string The body, or why it cannot be done.
     */
    private static function request_body( $order, array $want ) {
        $body = [ 'id' => $order->get_id() ];

        if ( isset( $want['status'] ) ) {
            $status = (string) $want['status'];
            // WooCommerce turns a status it does not know into `pending`, without a word.
            if ( ! array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ) {
                return sprintf( 'Status "%s" is not an order status on this store.', $status );
            }
            $body['status'] = $status;
        }

        if ( ! empty( $want['payment_method'] ) ) {
            $body['payment_method']       = (string) $want['payment_method'];
            $body['payment_method_title'] = CashFlow_Sync_Pull::payment_method_title( $body['payment_method'] );
        }

        // An address makes WooCommerce work out the totals again, so it goes in
        // only when it differs, and then only the fields that do.
        foreach ( [ 'billing', 'shipping' ] as $which ) {
            if ( ! array_key_exists( $which, $want ) || ! is_array( $want[ $which ] ) ) { continue; }
            $live = $order->get_address( $which );
            $diff = [];
            foreach ( $want[ $which ] as $field => $value ) {
                if ( array_key_exists( $field, $live ) && (string) $live[ $field ] !== (string) $value ) {
                    $diff[ $field ] = (string) $value;
                }
            }
            if ( $diff ) { $body[ $which ] = $diff; }
        }

        // array_key_exists, never isset or empty: an empty list says "remove
        // them", a missing key says "leave them alone".
        if ( array_key_exists( 'line_items', $want ) && is_array( $want['line_items'] ) ) {
            $lines = self::product_lines( $order, $want['line_items'], isset( $want['remove_lines'] ) ? (array) $want['remove_lines'] : [] );
            if ( is_string( $lines ) ) { return $lines; }
            $body['line_items'] = $lines;
        }
        if ( array_key_exists( 'shipping_lines', $want ) && is_array( $want['shipping_lines'] ) ) {
            $body['shipping_lines'] = self::match_lines( self::live_lines( $order, 'shipping' ), $want['shipping_lines'], 'method_id' );
        }
        if ( array_key_exists( 'fee_lines', $want ) && is_array( $want['fee_lines'] ) ) {
            $body['fee_lines'] = self::match_lines( self::live_lines( $order, 'fee' ), $want['fee_lines'], 'name' );
        }
        // Codes only: WooCommerce refuses a coupon line with an id, removes the
        // coupons it has and applies exactly the ones named.
        if ( array_key_exists( 'coupon_lines', $want ) && is_array( $want['coupon_lines'] ) ) {
            $body['coupon_lines'] = [];
            foreach ( $want['coupon_lines'] as $line ) {
                if ( isset( $line['code'] ) && '' !== (string) $line['code'] ) { $body['coupon_lines'][] = [ 'code' => (string) $line['code'] ]; }
            }
        }
        return $body;
    }

    /**
     * Product lines by WooCommerce's id. A line CashFlow has no id for yet is
     * looked up by its tag first: it may be here already, its answer lost.
     *
     * @return array|string The REST lines, or why it cannot be done.
     */
    private static function product_lines( $order, array $wanted, array $remove ) {
        $live   = [];   // item id => tag
        $by_tag = [];
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $tag = (string) $item->get_meta( self::LINE_UID_META );
            $live[ $item->get_id() ] = $tag;
            if ( '' !== $tag ) { $by_tag[ $tag ] = $item->get_id(); }
        }

        $out  = [];
        $keep = [];
        foreach ( $wanted as $i => $line ) {
            $tag = isset( $line['uid'] ) ? (string) $line['uid'] : '';
            $id  = isset( $line['id'] ) ? (int) $line['id'] : ( isset( $by_tag[ $tag ] ) ? $by_tag[ $tag ] : 0 );
            $new = array_intersect_key( $line, array_flip( [ 'quantity', 'subtotal', 'total' ] ) );
            if ( $id ) {
                if ( ! array_key_exists( $id, $live ) ) { return sprintf( 'line %d is not on this order in WooCommerce', $id ); }
                $keep[ $id ] = true;
                $out[]       = [ 'id' => $id ] + $new;
                continue;
            }
            // Without a tag a repeat could not see that the line is here, and would add it again.
            if ( '' === $tag ) { return sprintf( 'line %d has no id and no tag', $i + 1 ); }
            $product   = (int) ( isset( $line['product_id'] ) ? $line['product_id'] : 0 );
            $variation = (int) ( isset( $line['variation_id'] ) ? $line['variation_id'] : 0 );
            $problem   = CashFlow_Order_Applier::product_problem( $product, $variation );
            if ( $problem ) { return sprintf( 'Line %d: %s', $i + 1, $problem ); }
            $out[] = [ 'product_id' => $product ] + ( $variation ? [ 'variation_id' => $variation ] : [] ) + $new
                + [ 'meta_data' => [ [ 'key' => self::LINE_UID_META, 'value' => $tag ] ] ];
        }

        // Gone: what CashFlow names, and a line it added itself and no longer
        // wants. Any other line here is somebody else's and stays.
        $remove = array_map( 'intval', $remove );
        foreach ( $live as $id => $tag ) {
            if ( ! isset( $keep[ $id ] ) && ( '' !== $tag || in_array( $id, $remove, true ) ) ) {
                $out[] = [ 'id' => $id, 'quantity' => 0 ];   // the integer 0 is how WooCommerce removes a line
            }
        }
        return $out;
    }

    /**
     * Shipping and fee lines have no tag; they are matched by the value of $key.
     * Matched: updated in place. Not here yet: added. Not wanted: removed, which
     * WooCommerce does for a line whose $key is null.
     */
    private static function match_lines( array $live, array $wanted, $key ) {
        $out = [];
        foreach ( $wanted as $line ) {
            foreach ( $live as $i => $have ) {
                if ( (string) $have[ $key ] === (string) ( isset( $line[ $key ] ) ? $line[ $key ] : '' ) ) {
                    $line = [ 'id' => $have['id'] ] + $line;
                    unset( $live[ $i ] );
                    break;
                }
            }
            $out[] = $line;
        }
        foreach ( $live as $have ) { $out[] = [ 'id' => $have['id'], $key => null ]; }
        return $out;
    }

    private static function live_lines( $order, $type ) {
        $lines = [];
        foreach ( $order->get_items( $type ) as $item ) {
            $lines[] = 'shipping' === $type
                ? [ 'id' => $item->get_id(), 'method_id' => $item->get_method_id() ]
                : [ 'id' => $item->get_id(), 'name' => $item->get_name() ];
        }
        return $lines;
    }
}
