<?php
/**
 * AN ORDER ARRIVES WHOLE, WITH A VERSION (order.state@1).
 *
 * Runs the real CashFlow_Order_State and the real CashFlow_Order_Applier. The
 * harness copies what core does where it matters: prepare_object_for_database
 * skips the status, a changed line is saved at once, calculate_totals ends in a
 * save, and every read of an order is a fresh one.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-sync-pull.php';

const ID = 33047;

/** An order of 1,000 + 1,200 + 200 shipping, as CashFlow last saw it at version 5. */
function shop( array $over = [] ): void {
    CF_TestState::reset();
    CF_TestState::$fresh_orders = true;
    foreach ( [ 501, 502, 503 ] as $p ) { CF_TestState::$products[ $p ] = new WC_Product( $p ); }
    $o = new WC_Order( ID );
    $o->status  = 'on-hold';
    $o->address = [ 'billing' => [ 'address_1' => 'Hfiz.Jamll', 'city' => 'Multan' ], 'shipping' => [ 'address_1' => 'Hfiz.Jamll', 'city' => 'Multan' ] ];
    $o->items   = [
        11 => new CF_Test_Item( 11, 'line_item', '501', 1000 ),
        12 => new CF_Test_Item( 12, 'line_item', '502', 1200, 2 ),
        13 => new CF_Test_Item( 13, 'shipping', 'flat_rate', 200 ),
    ];
    $o->total = 2400; $o->shipping_total = 200;
    foreach ( $over as $k => $v ) { $o->$k = $v; }
    CF_TestState::$orders[ ID ] = $o;
}
function order(): WC_Order { return CF_TestState::$orders[ ID ]; }
function lines( string $type = 'line_item' ): array {
    return array_values( array_map( fn( $i ) => [ $i->id, $i->key, (int) $i->quantity, (int) $i->total ], order()->get_items( $type ) ) );
}
function note(): array { return order()->get_meta( 'cashflow_state' ) ?: []; }
function send( int $version, array $want, array $parts = [ 'edit' ], $base = [ 'version' => 5, 'total' => 2400, 'shipping' => 200 ] ): array {
    return CashFlow_Order_State::apply( [ 'order_id' => 'o-1', 'external_id' => (string) ID, 'version' => $version, 'attempt' => 1,
        'parts' => $parts, 'base' => $base, 'want' => $want ] );
}
const ITEMS = [ [ 'id' => 11, 'quantity' => 3, 'subtotal' => '3000', 'total' => '3000' ],
                [ 'uid' => 'u-1', 'product_id' => 503, 'quantity' => 1, 'subtotal' => '300', 'total' => '300' ] ];
const EDIT  = [ 'status' => 'processing', 'line_items' => ITEMS, 'remove_lines' => [ 12 ] ];
function is( array $r, string $outcome ): bool { return ( $r['outcome'] ?? '' ) === $outcome; }

echo "── the whole edit lands\n";
shop();
$r = send( 6, EDIT );
ok( 'it is applied', is( $r, 'applied' ), json_encode( $r ) );
ok( 'changed, removed and added lines are all right', lines() === [ [ 11, '501', 3, 3000 ], [ 1000, '503', 1, 300 ] ], json_encode( lines() ) );
ok( 'shipping, which was not named, stays', lines( 'shipping' ) === [ [ 13, 'flat_rate', 1, 200 ] ] );
ok( 'the new line carries its tag', order()->items[1000]->get_meta( '_cf_line_uid' ) === 'u-1' );
ok( 'the status is on the order and in the answer', order()->status === 'processing' && $r['order']['status'] === 'processing' );
ok( 'the answer has the new total', $r['order']['total'] === '3500', json_encode( $r ) );
ok( 'the order notes the version and its money', note() === [ 'v' => 6, 'money' => [ 'v' => 6, 'total' => 3500.0, 'shipping' => 200.0 ] ], json_encode( note() ) );
$saves = order()->saves;
ok( 'the money is saved in the transaction, the status after it',
    CF_TestState::$tx === [ 'start', 'commit' ] && $saves[ count( $saves ) - 2 ]['in_transaction'] && $saves[ count( $saves ) - 2 ]['status'] === 'on-hold'
    && ! end( $saves )['in_transaction'] && end( $saves )['status'] === 'processing' );
ok( 'the lock is gone', CF_TestState::$db_options === [] );

echo "── the same version again, and an older one\n";
$again = send( 6, EDIT );
$older = send( 4, [ 'status' => 'cancelled' ], [ 'status' ] );
ok( 'both are answered already_applied, with the order as it is now', is( $again, 'already_applied' ) && is( $older, 'already_applied' ) && $older['order']['status'] === 'processing' );
ok( 'and nothing was written', count( order()->saves ) === count( $saves ) );

echo "── its answer got lost, and the next version was made without the new ids\n";
$r = send( 7, [ 'status' => 'processing', 'line_items' => [ ITEMS[0], [ 'uid' => 'u-1', 'product_id' => 503, 'quantity' => 2, 'total' => '600' ] ], 'remove_lines' => [ 12 ] ] );
ok( 'our own change is not taken for somebody else\'s', is( $r, 'applied' ), json_encode( $r ) );
ok( 'the tagged line is changed, not added twice', lines() === [ [ 11, '501', 3, 3000 ], [ 1000, '503', 2, 600 ] ], json_encode( lines() ) );
$r = send( 8, [ 'status' => 'processing', 'line_items' => [ ITEMS[0] ], 'remove_lines' => [ 12 ] ] );
ok( 'a tagged line nobody wants any more is removed, though its id was never known', lines() === [ [ 11, '501', 3, 3000 ] ], json_encode( lines() ) );

echo "── somebody changed the money in WooCommerce\n";
shop( [ 'total' => 2500.0 ] );
$before = serialize( order() );
$r = send( 6, EDIT );
ok( 'the edit waits for a person', is( $r, 'conflict' ) && str_contains( $r['error'], 'total' ), json_encode( $r ) );
ok( 'and the order is untouched', serialize( order() ) === $before && CF_TestState::$tx === [] );
shop( [ 'shipping_total' => 0.0 ] );
ok( 'the same for shipping', str_contains( send( 6, EDIT )['error'] ?? '', 'shipping' ) );
shop( [ 'total' => 2500.0 ] );
$r = send( 6, [ 'status' => 'processing' ], [ 'status' ] );
ok( 'a status alone still goes', is( $r, 'applied' ) && order()->status === 'processing' );
ok( 'but does not make that money ours', note() === [ 'v' => 6, 'money' => null ], json_encode( note() ) );
ok( 'so an edit after it still waits', is( send( 7, EDIT, [ 'edit' ], [ 'version' => 5, 'total' => 2400, 'shipping' => 200 ] ), 'conflict' ) );
ok( 'a person who chose CashFlow\'s figures sends no base, and it goes', is( send( 8, EDIT, [ 'edit' ], null ), 'applied' ) );
shop();
order()->date_modified = 'moved';
ok( 'half a paisa of rounding is no change', is( send( 6, EDIT, [ 'edit' ], [ 'version' => 5, 'total' => 2400.005, 'shipping' => null ] ), 'applied' ) );

echo "── only what was sent\n";
shop();
$r = send( 6, [ 'status' => 'booked' ], [ 'status' ] );
ok( 'CashFlow\'s own statuses go as they are', order()->status === 'booked' );
ok( 'a status opens no transaction and works out no totals', CF_TestState::$tx === [] && ! in_array( 'calculate_totals', order()->calls, true ) );
$live = [ 'address_1' => 'Hfiz.Jamll', 'city' => 'Multan' ];
send( 7, [ 'status' => 'booked', 'billing' => $live, 'shipping' => $live ], [ 'address' ] );
ok( 'an address the shop has already does nothing', ! in_array( 'calculate_totals', order()->calls, true ) );
send( 8, [ 'status' => 'booked', 'billing' => [ 'address_1' => 'Hafiz Jamal Metro Station', 'city' => 'Multan' ], 'shipping' => $live ], [ 'address' ] );
$sent = end( CF_TestState::$created );
ok( 'only the corrected field is sent', $sent['billing'] === [ 'address_1' => 'Hafiz Jamal Metro Station' ] && ! isset( $sent['shipping'] ), json_encode( $sent ) );
ok( 'and it is on the order, beside the city', order()->address['billing'] === [ 'address_1' => 'Hafiz Jamal Metro Station', 'city' => 'Multan' ] );
shop();
send( 6, [ 'status' => 'on-hold', 'payment_method' => 'bacs' ] );
ok( 'a payment method does not work out the totals', order()->payment_method === 'bacs' && ! in_array( 'calculate_totals', order()->calls, true ) );

echo "── missing is not empty\n";
shop();
send( 6, [ 'status' => 'on-hold', 'shipping_lines' => [], 'fee_lines' => [ [ 'name' => 'Eid', 'total' => '-100' ] ] ] );
ok( 'an empty list removes the shipping, a fee is added, the products stay', lines( 'shipping' ) === [] && lines( 'fee' ) === [ [ 1000, 'Eid', 1, -100 ] ] && count( lines() ) === 2 );
send( 7, [ 'status' => 'on-hold', 'shipping_lines' => [ [ 'method_id' => 'flat_rate', 'method_title' => 'Flat', 'total' => '250' ] ], 'fee_lines' => [ [ 'name' => 'Eid', 'total' => '-50' ] ] ] );
ok( 'the fee is changed in place, never added twice', lines( 'fee' ) === [ [ 1000, 'Eid', 1, -50 ] ] && count( lines( 'shipping' ) ) === 1 );
send( 8, [ 'status' => 'on-hold', 'fee_lines' => [] ] );
ok( 'and removed when it is not wanted', lines( 'fee' ) === [] && order()->total === 2450.0, (string) order()->total );

echo "── what cannot be done leaves nothing behind\n";
shop();
$before = serialize( order() );
$r = send( 6, EDIT + [ 'coupon_lines' => [ [ 'code' => 'gone' ] ] ] );
ok( 'a coupon the store refuses: failed, in WooCommerce\'s words', is( $r, 'failed' ) && str_contains( $r['error'], 'Coupon "gone"' ), json_encode( $r ) );
ok( 'the lines and totals saved on the way are taken back, and forgotten by the cache', serialize( order() ) === $before && CF_TestState::$cache_flushes === 1 );
CF_TestState::$throw_on_calculate_totals = new RuntimeException( 'deadlock found' );
$r = send( 6, EDIT );
CF_TestState::$throw_on_calculate_totals = null;
ok( 'a crash halfway: the same', is( $r, 'failed' ) && serialize( order() ) === $before && CF_TestState::$db_options === [], json_encode( $r ) );
ok( 'and the next try does it all', is( send( 6, EDIT ), 'applied' ) && order()->total === 3500.0 );

foreach ( [
    'a product that is not in the store'  => [ [ 'line_items' => [ [ 'uid' => 'u', 'product_id' => 999, 'quantity' => 1 ] ] ], '#999 does not exist' ],
    'a line that is not on the order'     => [ [ 'line_items' => [ [ 'id' => 77, 'quantity' => 1 ] ] ], 'line 77 is not on this order' ],
    'a new line without its tag'          => [ [ 'line_items' => [ [ 'product_id' => 501, 'quantity' => 1 ] ] ], 'no tag' ],
    'a status this store does not know'   => [ [ 'status' => 'refused' ], '"refused" is not an order status' ],
] as $what => [ $want, $why ] ) {
    shop();
    $before = serialize( order() );
    $r = send( 6, $want );
    ok( "$what: failed, said, untouched", is( $r, 'failed' ) && str_contains( $r['error'], $why ) && serialize( order() ) === $before, json_encode( $r ) );
}
CF_TestState::$orders = [];
ok( 'an order that is not there', is( send( 6, EDIT ), 'failed' ) );
ok( 'a message without a version', is( CashFlow_Order_State::apply( [ 'external_id' => ID, 'want' => [], 'parts' => [] ] ), 'failed' ) );

echo "── cut off between the money and the status\n";
shop();
$note = null;
CF_TestState::$on_status = function () { CF_TestState::$on_status = null; throw new RuntimeException( 'mail server' ); };
$crashed = false;
try { send( 6, EDIT ); } catch ( RuntimeException $e ) { $crashed = true; }
ok( 'the money is there, its version is not', $crashed && order()->total === 3500.0 && order()->status === 'on-hold' && note()['v'] === 0 && note()['money']['v'] === 6, json_encode( note() ) );
$r = send( 6, EDIT );
ok( 'the repeat is no conflict and adds nothing twice', is( $r, 'applied' ) && order()->status === 'processing' && count( lines() ) === 2 && order()->total === 3500.0, json_encode( $r ) );
shop();
CF_TestState::$on_status = function () { CF_TestState::$on_status = null; throw new RuntimeException( 'mail server' ); };
try { send( 6, EDIT ); } catch ( RuntimeException $e ) {}
order()->total = 9000.0;
ok( 'but a person\'s change in between is seen', is( send( 6, EDIT ), 'conflict' ) );

echo "── two runs at once\n";
shop();
$second = null;
CF_TestState::$on_calculate_totals = function () use ( &$second ) { CF_TestState::$on_calculate_totals = null; $second = send( 6, EDIT ); };
$first = send( 6, EDIT );
ok( 'the second one waits its turn', is( $first, 'applied' ) && is( $second, 'failed' ) && str_contains( $second['error'], 'Another run' ), json_encode( $second ) );
ok( 'and the line is there once', count( lines() ) === 2 );
shop();
$before = serialize( order() );
CF_TestState::$on_calculate_totals = function () { CF_TestState::$on_calculate_totals = null; CF_TestState::$db_options = array_map( fn() => time() . ':other', CF_TestState::$db_options ); };
$r = send( 6, EDIT );
ok( 'a run that lost its lock keeps nothing, and leaves the other\'s lock', is( $r, 'failed' ) && serialize( order() ) === $before && count( CF_TestState::$db_options ) === 1, json_encode( $r ) );

echo "── the poll\n";
shop();
CF_TestState::$options['cashflow_connection_secret'] = 's';
CF_TestState::$api_responses['/plugin/sync/poll'][] = [ 'ok' => true, 'status' => 200, 'data' => [ 'order_states' => [
    [ 'version' => 3 ],
    [ 'order_id' => 'o-0', 'external_id' => '1', 'version' => 9, 'parts' => [ 'status' ], 'base' => null, 'want' => [ 'status' => 'completed' ] ],
    [ 'order_id' => 'o-1', 'external_id' => (string) ID, 'version' => 1766650000123, 'parts' => [ 'status' ], 'base' => null, 'want' => [ 'status' => 'completed' ] ],
] ] ];
for ( $i = 0; $i < 2; $i++ ) { CF_TestState::$api_responses['/plugin/sync/ack'][] = [ 'ok' => true, 'status' => 200, 'data' => [ 'ok' => true ] ]; }
( new CashFlow_Sync_Pull() )->tick();
$acks = array_column( array_filter( CF_TestState::$api_calls, fn( $c ) => $c['endpoint'] === '/plugin/sync/ack' ), 'body' );
ok( 'one bad order does not stop the next', count( $acks ) === 2 && order()->status === 'completed' );
ok( 'a failure is answered with its reason', $acks[0] === [ 'order_id' => 'o-0', 'version' => 9, 'outcome' => 'failed', 'error' => 'order not found in WooCommerce' ], json_encode( $acks[0] ) );
ok( 'a success with the version it is about and the order', $acks[1]['version'] === 1766650000123 && $acks[1]['outcome'] === 'applied' && $acks[1]['order']['status'] === 'completed' );

summary();
