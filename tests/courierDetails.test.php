<?php
/**
 * COURIER DETAILS ARRIVE ON THE POLL, ARE SAVED ONCE, AND ARE ANSWERED.
 *
 * Runs the real tick. Only the network (CashFlow_Plugin::api_request) is faked.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-sync-pull.php';
require_once __DIR__ . '/../includes/class-courier-details.php';

const ACK = '/plugin/courier-details/ack';

function details( array $over = [] ): array {
    return array_merge( [ 'id' => 'o-1', 'version' => 'v-1', 'order_id' => '77', 'order_number' => 'ZEN-1',
        'courier_name' => 'PostEx', 'tracking_number' => 'T1', 'status' => 'Booked' ], $over );
}
/** One tick with these entries. Returns the answers sent, or null when none was. */
function tick_with( $entries, bool $ack_ok = true ): ?array {
    CF_TestState::$api_calls = [];
    CF_TestState::$api_responses['/plugin/sync/poll'][] = [ 'ok' => true, 'status' => 200, 'data' => [ 'order_states' => [], 'courier_details' => $entries ] ];
    CF_TestState::$api_responses[ ACK ][] = $ack_ok ? [ 'ok' => true, 'status' => 200, 'data' => [ 'ok' => true ] ] : [ 'ok' => false, 'status' => 500, 'data' => null ];
    ( new CashFlow_Sync_Pull() )->tick();
    $acks = array_values( array_filter( CF_TestState::$api_calls, fn( $c ) => $c['endpoint'] === ACK ) );
    if ( count( $acks ) > 1 ) { throw new RuntimeException( 'more than one answer was sent' ); }
    return $acks ? $acks[0]['body']['results'] : null;
}
function store( array $meta = [] ): WC_Order {
    CF_TestState::reset();
    CF_TestState::$options['cashflow_connection_secret'] = 'secret-xyz';
    return CF_TestState::$orders[77] = new WC_Order( 77, $meta );
}
function log_text(): string { return json_encode( CF_TestState::$log ); }

echo "── saved on the order, with one private note\n";
$o = store();
$r = tick_with( [ details() ] );
ok( 'answered saved, naming the version', $r === [ [ 'id' => 'o-1', 'version' => 'v-1', 'outcome' => 'saved' ] ], json_encode( $r ) );
ok( 'all three are on the order', $o->all_meta() === [ '_cashflow_courier_name' => 'PostEx', '_cashflow_tracking_number' => 'T1', '_cashflow_courier_status' => 'Booked' ] );
ok( 'one save', count( $o->saves ) === 1 );
ok( 'one note, not shown to the customer', $o->notes === [ [ 'CashFlow update. Courier: PostEx | Tracking: T1 | Status: Booked', false ] ], json_encode( $o->notes ) );

echo "── the same details again change nothing\n";
$r = tick_with( [ details() ] );
ok( 'still answered saved', ( $r[0]['outcome'] ?? '' ) === 'saved' );
ok( 'no second save and no second note', count( $o->saves ) === 1 && count( $o->notes ) === 1 );

echo "── an empty value wipes nothing\n";
tick_with( [ details( [ 'courier_name' => '', 'tracking_number' => '', 'status' => 'Delivered' ] ) ] );
ok( 'the courier and tracking stay, the status moves', $o->get_meta( '_cashflow_tracking_number' ) === 'T1'
    && $o->get_meta( '_cashflow_courier_name' ) === 'PostEx' && $o->get_meta( '_cashflow_courier_status' ) === 'Delivered' );

echo "── one bad order does not stop the others\n";
$o = store();
CF_TestState::$orders[78] = new class( 78 ) extends WC_Order { public function save() { throw new RuntimeException( 'disk full' ); } };
$r = tick_with( [ details( [ 'id' => 'o-0', 'order_id' => '404' ] ), 'junk', details( [ 'id' => 'o-2', 'order_id' => '78' ] ), details() ] );
ok( 'each has its own answer, in one call', array_column( $r, 'outcome', 'id' ) === [ 'o-0' => 'not_found', 'o-2' => 'failed', 'o-1' => 'saved' ], json_encode( $r ) );
ok( 'the failure says why', ( $r[1]['error'] ?? '' ) === 'disk full' );
ok( 'and each is in the activity log', str_contains( log_text(), 'not in WooCommerce' ) && str_contains( log_text(), 'disk full' ) && str_contains( log_text(), 'no id' ) );

echo "── markup is not saved\n";
$o = store();
tick_with( [ details( [ 'courier_name' => '<b>PostEx</b>' ] ) ] );
ok( 'only the text', $o->get_meta( '_cashflow_courier_name' ) === 'PostEx' );

echo "── an answer CashFlow did not take is logged\n";
store();
tick_with( [ details() ], false );
ok( 'in the activity log', str_contains( log_text(), 'did not take the answer' ), log_text() );

echo "── nothing waiting, nothing sent\n";
store();
ok( 'an empty list sends no answer', tick_with( [] ) === null );
ok( 'nor does a reply that is not a list', tick_with( 'x' ) === null );

echo "── the shop no longer listens for them\n";
$src = file_get_contents( __DIR__ . '/../includes/class-sync.php' ) . file_get_contents( __DIR__ . '/../admin/views/settings.php' );
ok( 'the old address is gone', ! str_contains( $src, 'courier-meta' ) );
ok( 'the plugin loads the new class', str_contains( file_get_contents( __DIR__ . '/../woo-cashflow.php' ), "'includes/class-courier-details.php'" ) );

summary();
