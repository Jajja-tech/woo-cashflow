<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Courier_Details
 *
 * Saves the courier, tracking number, parcel status and payment figures that
 * CashFlow hands out on the one minute poll. CashFlow used to call this site to
 * deliver them, and the site's host refused those calls.
 *
 * The other side of the contract is cashflow-backend/src/orderSync/courierDetails.js.
 */
class CashFlow_Courier_Details {

    const FIELDS = [
        'courier_name'    => [ '_cashflow_courier_name', 'Courier' ],
        'tracking_number' => [ '_cashflow_tracking_number', 'Tracking' ],
        'status'          => [ '_cashflow_courier_status', 'Status' ],
    ];

    /**
     * Save every entry, then answer for all of them in one call. An answer
     * that is lost is safe: CashFlow hands the same details out again and
     * save() finds nothing to change.
     */
    public static function run( array $entries, $secret ) {
        $results = [];
        foreach ( $entries as $entry ) {
            if ( ! is_array( $entry ) || empty( $entry['id'] ) || empty( $entry['version'] ) ) {
                CashFlow_Plugin::log( 'courier_meta_updated', 'order', 0, 'error', 'Skipped courier details with no id' );
                continue;
            }
            $order_id = isset( $entry['order_id'] ) ? (int) $entry['order_id'] : 0;
            // One bad order must not stop the others.
            try {
                $result = self::save( $order_id, $entry );
            } catch ( Throwable $e ) {
                $result = [ 'outcome' => 'failed', 'error' => $e->getMessage() ];
            }
            if ( 'saved' !== $result['outcome'] ) {
                CashFlow_Plugin::log( 'courier_meta_updated', 'order', $order_id, 'error', $result['error'] );
            }
            $results[] = [ 'id' => (string) $entry['id'], 'version' => (string) $entry['version'] ] + $result;
        }
        if ( ! $results ) { return; }

        $res = CashFlow_Plugin::api_request( '/plugin/courier-details/ack', 'POST', [ 'results' => $results ], $secret );
        if ( empty( $res['ok'] ) ) {
            CashFlow_Plugin::log( 'sync_pull_ack', 'store', 0, 'error',
                'CashFlow did not take the answer for courier details: ' . CashFlow_Sync_Pull::describe_failure( $res ) );
        }
    }

    /** @return array { outcome: 'saved'|'not_found'|'failed', error? } */
    private static function save( $order_id, array $entry ) {
        $order = $order_id > 0 ? wc_get_order( $order_id ) : false;
        // instanceof also leaves out refunds, which wc_get_order can return.
        if ( ! $order instanceof WC_Order ) {
            return [ 'outcome' => 'not_found', 'error' => 'This order is not in WooCommerce' ];
        }

        $changed = false;
        $note    = [];
        foreach ( self::FIELDS as $name => [ $key, $label ] ) {
            $value = isset( $entry[ $name ] ) ? sanitize_text_field( $entry[ $name ] ) : '';
            if ( '' === $value ) { continue; } // nothing said about it
            $note[] = $label . ': ' . $value;
            if ( (string) $order->get_meta( $key ) === $value ) { continue; }
            $order->update_meta_data( $key, $value );
            $changed = true;
        }
        if ( ! $changed ) { $note = []; }
        // The advance and the amount to collect, for the orders list and the
        // totals (class-advance.php). Zero is a figure, not a missing one.
        $pay = isset( $entry['payment'] ) && is_array( $entry['payment'] ) ? $entry['payment'] : null;
        if ( $pay ) {
            if ( ! is_numeric( $pay['advance_amount'] ?? null ) || ! is_numeric( $pay['cod_amount'] ?? null ) || empty( $pay['payment_status'] ) ) {
                return [ 'outcome' => 'failed', 'error' => 'CashFlow sent payment figures that are not complete' ];
            }
            $figures = [
                CashFlow_Advance::META_ADVANCE => wc_format_decimal( $pay['advance_amount'], 2 ),
                CashFlow_Advance::META_COD     => wc_format_decimal( $pay['cod_amount'], 2 ),
                CashFlow_Advance::META_STATUS  => sanitize_text_field( $pay['payment_status'] ),
            ];
            foreach ( $figures as $key => $value ) {
                if ( (string) $order->get_meta( $key ) === (string) $value ) { continue; }
                $order->update_meta_data( $key, $value );
                $changed = true;
            }
        }
        if ( ! $changed ) { return [ 'outcome' => 'saved' ]; }

        $order->save();
        // The panel on the order lists the payments themselves, so they need no note.
        if ( ! $note ) { return [ 'outcome' => 'saved' ]; }
        $order->add_order_note( 'CashFlow update. ' . implode( ' | ', $note ), false ); // private
        CashFlow_Plugin::log( 'courier_meta_updated', 'order', $order->get_id(), 'success', implode( ' | ', $note ) );
        return [ 'outcome' => 'saved' ];
    }
}
