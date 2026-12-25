<?php
/**
 * THE SHOP BRINGS ITS OWN ORDERS AND DELIVERY METHODS.
 *
 * Runs the real tick and the real check job, with the real SQL on SQLite. Only
 * the network is faked: cashflow() below plays the server's side of the contract.
 */
namespace Automattic\WooCommerce\Utilities {
    class OrderUtil {
        public static bool $hpos = true;
        public static function custom_orders_table_usage_is_enabled() { return self::$hpos; }
    }
}
namespace {
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/support/ordersDb.php';
foreach ( [ 'class-sync-pull', 'class-advance', 'class-courier-details', 'class-orders' ] as $f ) { require_once __DIR__ . "/../includes/$f.php"; }
use Automattic\WooCommerce\Utilities\OrderUtil;

const NOW = 1798192800; // 2026-12-25 10:00:00 UTC
CashFlow_Orders::$clock = fn() => (float) $GLOBALS['t'];

/** A shop with these orders, all known to WooCommerce. */
function shop( array $ids = [] ): void {
    CF_TestState::reset();
    CF_TestState::$options['cashflow_connection_secret'] = 'secret-xyz';
    $GLOBALS['wpdb'] = new CF_Orders_WPDB();
    $GLOBALS['t']    = NOW;
    OrderUtil::$hpos = true;
    foreach ( $ids as $id ) { place( $id ); }
}
function place( int $id, ...$row ): void {
    CF_TestState::$orders[ $id ] = new WC_Order( $id );
    $GLOBALS['wpdb']->add( $id, ...$row );
}
function calls( string $endpoint ): array {
    return array_values( array_map( fn( $c ) => is_string( $c['body'] ) ? json_decode( $c['body'], true ) : $c['body'],
        array_filter( CF_TestState::$api_calls, fn( $c ) => $c['endpoint'] === $endpoint ) ) );
}
function answers( string $endpoint, ...$bodies ): void {
    foreach ( $bodies as $b ) {
        CF_TestState::$api_responses[ $endpoint ][] = is_int( $b )
            ? [ 'ok' => false, 'status' => $b, 'data' => [ 'error' => 'no' ] ]
            : ( $b instanceof Closure ? $b : [ 'ok' => true, 'status' => 200, 'data' => $b ] );
    }
}
function tick( array $reply = [] ): array {
    CF_TestState::$api_calls = [];
    answers( '/plugin/sync/poll', [ 'order_states' => [], 'commands' => [] ] + $reply );
    ( new CashFlow_Sync_Pull() )->tick();
    return calls( '/plugin/sync/poll' )[0];
}
function sent_ids(): array {
    return array_merge( [], ...array_map( fn( $b ) => array_column( $b['orders'], 'id' ), calls( CashFlow_Orders::EP_ORDERS ) ) );
}
function log_text(): string { return (string) json_encode( CF_TestState::$log ); }

/** CashFlow's side: it holds $have, and walks the pages as shop_order_check_page() does. */
class Cashflow {
    public int $after = 0; public bool $done = false; public array $pages = []; public array $refuses = [];
    public function __construct( public array $have = [] ) {
        for ( $i = 0; $i < 400; $i++ ) {
            answers( CashFlow_Orders::EP_LIST, fn( $c ) => $this->ok( $this->page( json_decode( $c['body'], true ) ) ) );
            answers( CashFlow_Orders::EP_ORDERS, fn( $c ) => $this->ok( $this->take( json_decode( $c['body'], true ) ) ) );
        }
    }
    private function ok( $d ) { return [ 'ok' => true, 'status' => 200, 'data' => $d ]; }
    private function page( array $p ): array {
        $this->pages[] = $p;
        if ( $p['after_id'] !== $this->after || $this->done ) { return [ 'state' => 'stale' ]; }
        $missing = array_values( array_diff( $p['ids'], $this->have, $this->refuses ) );
        if ( $missing ) { return [ 'state' => 'send', 'missing' => $missing ]; }
        $this->after = (int) $p['last_id'];
        if ( $p['more'] ) { return [ 'state' => 'next', 'after_id' => $this->after ]; }
        $this->done = true;
        return [ 'state' => 'done' ];
    }
    private function take( array $b ): array {
        foreach ( $b['orders'] as $o ) { $this->have[] = (string) $o['id']; }
        foreach ( $b['unreadable'] as $u ) { $this->refuses[] = $u['id']; }
        return [ 'added' => count( $b['orders'] ), 'refused' => array_map( fn( $u ) => [ 'external_id' => $u['id'], 'reason' => $u['error'] ], $b['unreadable'] ) ];
    }
}
/** Run every waiting check job, as Action Scheduler does. Returns how many ran. */
function run_jobs( int $max = 50 ): int {
    for ( $n = 0; $n < $max; $n++ ) {
        $id = array_search( 'pending', array_column( CF_TestState::$as_singles, 'status', null ), true );
        if ( false === $id ) { return $n; }
        $key = array_keys( CF_TestState::$as_singles )[ $id ];
        CF_TestState::$as_singles[ $key ]['status'] = 'in-progress';
        ( new CashFlow_Orders() )->check( ...CF_TestState::$as_singles[ $key ]['args'] );
        CF_TestState::$as_singles[ $key ]['status'] = 'complete';
    }
    return $n;
}
$list = [ 'check_id' => 'c-1', 'after_id' => 0, 'since' => null ];

echo "── the poll names the newest orders until CashFlow has them all\n";
shop( [ 10, 11, 12 ] );
$body = tick( [ 'orders_wanted' => [ '12' ] ] + [] );
ok( 'newest first, as text', $body['recent_orders'] === [ '12', '11', '10' ], json_encode( $body ) );
ok( 'it says what it can do', ! array_diff( [ 'order.push@1', 'shipping.report@1', 'order.payment@1' ], $body['supports'] ) );
shop( [ 10, 11, 12 ] );
answers( CashFlow_Orders::EP_ORDERS, [ 'added' => 1, 'refused' => [] ] );
tick( [ 'orders_wanted' => [ '12' ] ] );
ok( 'the one that is missing is sent whole', sent_ids() === [ 12 ] );
ok( 'they are named again, because CashFlow has not said that it has them all', isset( tick( [ 'orders_wanted' => [] ] )['recent_orders'] ) );
ok( 'after that they are not named', ! isset( tick()['recent_orders'] ) );
place( 13 );
ok( 'a new order starts it again', tick()['recent_orders'][0] === '13' );
ok( 'an answer without the list is not "I have them all"', isset( tick()['recent_orders'] ) );
tick( [ 'orders_wanted' => [] ] );
CF_TestState::$options['cashflow_connection_secret'] = 'another';
ok( 'a new connection starts from nothing', isset( tick()['recent_orders'] ) );

echo "── only real orders, and not one that is still being written\n";
foreach ( [ true, false ] as $hpos ) {
    shop( [ 10 ] );
    OrderUtil::$hpos = $hpos;
    $wpdb->clear( $hpos ? 'wp_posts' : 'wp_wc_orders' );
    foreach ( [ 'auto-draft', 'draft', 'trash', 'wc-checkout-draft', 'new' ] as $i => $status ) { $wpdb->add( 20 + $i, $status ); }
    $wpdb->add( 30, 'wc-completed', '2026-12-20 10:00:00', 'shop_order_refund' );
    $wpdb->add( 31, 'wc-pending', gmdate( 'Y-m-d H:i:s', NOW - 59 ) );
    $where = $hpos ? 'in WooCommerce\'s own table' : 'in wp_posts';
    ok( "$where", tick()['recent_orders'] === [ '10' ], json_encode( calls( '/plugin/sync/poll' ) ) );
    $GLOBALS['t'] += 1;
    ok( 'a minute later it counts', tick()['recent_orders'] === [ '31', '10' ] );
}

echo "── a database that does not answer is not an empty shop\n";
shop( [ 10 ] );
$wpdb->fail = 'Table is marked as crashed';
ok( 'the poll still runs and names nothing', ! isset( tick()['recent_orders'] ) );
ok( 'and it is said', str_contains( log_text(), 'marked as crashed' ) );
$wpdb->fail = null; new Cashflow();
CashFlow_Orders::after_poll( [ 'order_list' => $list ], null, 's' );
$wpdb->fail = 'gone away';
run_jobs();
ok( 'the check does not tell CashFlow that it is done', calls( CashFlow_Orders::EP_LIST ) === [] );

echo "── an order that cannot be read is named, and does not stop the others\n";
shop( [ 10, 12 ] );
CF_TestState::$orders[11] = new class( 11 ) extends WC_Order { public function get_status() { throw new RuntimeException( 'broken by a plugin' ); } };
CF_TestState::$orders[14] = new WC_Order( 14, [ 'cashflow_order_number' => str_repeat( 'x', CashFlow_Orders::MAX_BYTES ) ] );
answers( CashFlow_Orders::EP_ORDERS, [ 'added' => 2, 'refused' => [ [ 'external_id' => '11', 'reason' => 'The shop could not read it' ] ] ] );
tick( [ 'orders_wanted' => [ '10', '11', '12', '13', '14' ] ] );
$b = calls( CashFlow_Orders::EP_ORDERS )[0];
ok( 'the good ones are sent', array_column( $b['orders'], 'id' ) === [ 10, 12 ] );
ok( 'the others with the reason', array_column( $b['unreadable'], 'gone', 'id' ) === [ 11 => false, 13 => true, 14 => false ], json_encode( $b['unreadable'] ) );
ok( 'which is the real one', $b['unreadable'][0]['error'] === 'broken by a plugin' && str_contains( $b['unreadable'][2]['error'], 'too large' ) );
ok( 'and the refusal is in the activity log of that order', in_array( 11, array_column( CF_TestState::$log, 'object_id' ), true ) );

echo "── batches\n";
shop( range( 1, 60 ) );
$cf = new Cashflow();
tick( [ 'orders_wanted' => array_map( 'strval', range( 1, 60 ) ) ] );
ok( 'at most 25 in one request', array_map( fn( $c ) => count( $c['orders'] ), calls( CashFlow_Orders::EP_ORDERS ) ) === [ 25, 25, 10 ] );
shop();
foreach ( [ 1, 2, 3 ] as $id ) { CF_TestState::$orders[ $id ] = new WC_Order( $id, [ 'cashflow_order_number' => str_repeat( 'x', 1200000 ) ] ); }
place( 9 ); new Cashflow();
tick( [ 'orders_wanted' => [ '1', '2', '3' ] ] );
ok( 'large ones travel alone', array_map( fn( $c ) => count( $c['orders'] ), calls( CashFlow_Orders::EP_ORDERS ) ) === [ 1, 1, 1 ] );
shop( [ 5, 6 ] );
answers( CashFlow_Orders::EP_ORDERS, 500 );
answers( CashFlow_Orders::EP_METHODS, 500 );
tick( [ 'orders_wanted' => [ '6', '5' ], 'order_prefix' => '1SH-' ] );
ok( 'a send that fails is said, and the orders stay unknown', str_contains( log_text(), 'New orders were not sent: HTTP 500' ) && isset( tick()['recent_orders'] ) );

echo "── the whole list, page by page, in its own job\n";
shop( range( 1, 1200 ) );
$wpdb->add( 1300, 'trash' );
$cf = new Cashflow( array_map( 'strval', array_diff( range( 1, 1200 ), [ 3, 700, 1199 ] ) ) );
tick( [ 'order_list' => $list ] );
ok( 'the tick itself sends none of it', calls( CashFlow_Orders::EP_LIST ) === [] );
tick( [ 'order_list' => $list ] );
ok( 'and starts one job, not one a minute', count( CF_TestState::$as_singles ) === 1 );
run_jobs();
ok( 'every page was seen', $cf->done && $cf->after === 1200 );
ok( 'only the missing ones were sent', sent_ids() === [ 3, 700, 1199 ], json_encode( sent_ids() ) );
ok( 'the first page says how many there are, the others do not', $cf->pages[0]['total'] === 1200 && ! isset( end( $cf->pages )['total'] ) );

echo "── only orders since the date CashFlow names\n";
shop( [ 2 ] );
place( 1, 'wc-completed', '2026-11-01 00:00:00' );
place( 3, 'wc-completed', '2026-12-01 00:00:00' );
$cf = new Cashflow();
CashFlow_Orders::after_poll( [ 'order_list' => [ 'since' => '2026-12-01T00:00:00+00:00' ] + $list ], null, 's' );
run_jobs();
ok( 'the older one is left out', $cf->pages[0]['ids'] === [ '2', '3' ] && $cf->pages[0]['total'] === 2, json_encode( $cf->pages[0] ) );

echo "── out of time: the next run goes on, and the chain does not end\n";
shop( range( 1, 300 ) );
$cf = new Cashflow();
CashFlow_Orders::$clock = function () { return (float) ( $GLOBALS['t'] += 0.5 ); };
CashFlow_Orders::after_poll( [ 'order_list' => $list ], null, 's' );
$runs = run_jobs();
CashFlow_Orders::$clock = fn() => (float) $GLOBALS['t'];
ok( 'it took more than one run', $runs > 2, "$runs" );
ok( 'and everything came in once', $cf->done && count( sent_ids() ) === 300 && count( array_unique( sent_ids() ) ) === 300 );

echo "── it stops where it cannot go on, and says so\n";
$stops = [
    'CashFlow answers with an error' => [ [ 500 ], 'HTTP 500' ],
    'the same orders are asked for twice' => [ [ [ 'state' => 'send', 'missing' => [ '1' ] ], [ 'state' => 'send', 'missing' => [ '1' ] ], [ 'state' => 'send', 'missing' => [ '1' ] ] ], 'keeps asking for the same 1 orders' ],
    'an answer it does not know' => [ [ [ 'state' => 'dance' ] ], 'does not know' ],
    'a page that does not move on' => [ [ [ 'state' => 'next', 'after_id' => 0 ] ], 'does not know' ],
];
foreach ( $stops as $what => [ $replies, $said ] ) {
    shop( [ 1 ] );
    answers( CashFlow_Orders::EP_LIST, ...$replies );
    answers( CashFlow_Orders::EP_ORDERS, [ 'added' => 0 ], [ 'added' => 0 ], [ 'added' => 0 ] );
    CashFlow_Orders::after_poll( [ 'order_list' => $list ], null, 's' );
    ok( $what, run_jobs() === 1 && str_contains( log_text(), $said ), log_text() );
}
shop( [ 1 ] );
answers( CashFlow_Orders::EP_LIST, [ 'state' => 'stale' ] );
CashFlow_Orders::after_poll( [ 'order_list' => $list ], null, 's' );
ok( 'a check that is no longer the current one ends quietly', run_jobs() === 1 && CF_TestState::$log === [] );

echo "── the prefix CashFlow holds\n";
shop();
tick( [ 'order_prefix' => '1SH-' ] );
ok( 'is saved', get_option( 'cashflow_order_prefix' ) === '1SH-' );
$n = count( CF_TestState::$log ); tick( [ 'order_prefix' => '1SH-' ] ); tick();
ok( 'once, and an answer without it changes nothing', count( CF_TestState::$log ) === $n && get_option( 'cashflow_order_prefix' ) === '1SH-' );
tick( [ 'order_prefix' => '' ] );
ok( 'an empty one gives the shop its own back', get_option( 'cashflow_order_prefix', null ) === null );

echo "── delivery methods\n";
class CF_Method {
    public function __construct( public string $id, private int $instance = 0, private string $title = '', private string $cost = '' ) {}
    public function get_instance_id() { return $this->instance; }
    public function get_title() { return $this->title; }
    public function get_method_title() { return 'Kind: ' . $this->id; }
    public function get_option( $k, $empty = null ) { return 'cost' === $k ? $this->cost : throw new LogicException( $k ); }
}
class WC_Shipping_Zones {
    public static array $zones = [];
    public static function get_zones() { return array_map( fn( $id ) => [ 'zone_id' => $id ], array_filter( array_keys( self::$zones ) ) ); }
    public static function get_zone( $id ) {
        return new class( self::$zones[ $id ] ?? [] ) { public function __construct( private array $m ) {} public function get_shipping_methods() { return $this->m; } };
    }
}
shop();
WC_Shipping_Zones::$zones = [ 4 => [ 7 => new CF_Method( 'flat_rate', 7, 'Standard', '250' ) ], 0 => [ 9 => new CF_Method( 'free_shipping', 9, 'Free' ) ] ];
answers( CashFlow_Orders::EP_METHODS, [ 'ok' => true ] );
tick( [ 'shipping_methods_wanted' => true ] );
ok( 'of every zone, and of everywhere else', calls( CashFlow_Orders::EP_METHODS )[0]['methods'] === [
    [ 'method_id' => 'flat_rate', 'instance_id' => 7, 'title' => 'Standard', 'cost' => '250' ],
    [ 'method_id' => 'free_shipping', 'instance_id' => 9, 'title' => 'Free', 'cost' => '' ],
] );
WC_Shipping_Zones::$zones = [];
answers( CashFlow_Orders::EP_METHODS, [ 'ok' => true ] );
tick( [ 'shipping_methods_wanted' => true ] );
ok( 'without zones, the kinds WooCommerce offers', calls( CashFlow_Orders::EP_METHODS )[0]['methods'] === [
    [ 'method_id' => 'flat_rate', 'instance_id' => null, 'title' => 'Kind: flat_rate', 'cost' => '' ] ] );
ok( 'and only when asked', tick() && calls( CashFlow_Orders::EP_METHODS ) === [] );

echo "── payment figures, saved like the payments panel saves them\n";
$pay = fn( $a, $c, $s = 'partial', array $over = [] ) => [ 'courier_details' => [ $over + [ 'id' => 'o', 'version' => 'v', 'order_id' => '77', 'courier_name' => null, 'tracking_number' => null, 'status' => null,
    'payment' => [ 'advance_amount' => $a, 'cod_amount' => $c, 'payment_status' => $s ] ] ] ];
$outcome = fn() => calls( '/plugin/courier-details/ack' )[0]['results'][0];
shop( [ 77 ] );
$o = CF_TestState::$orders[77];
for ( $i = 0; $i < 9; $i++ ) { answers( '/plugin/courier-details/ack', [ 'ok' => true ] ); }
tick( $pay( 500, 1049.5 ) );
ok( 'all three', $o->all_meta() === [ 'cashflow_advance_amount' => '500.00', 'cashflow_cod_amount' => '1049.50', 'cashflow_payment_status' => 'partial' ], json_encode( $o->all_meta() ) );
ok( 'one save, no note', count( $o->saves ) === 1 && $o->notes === [] && $outcome()['outcome'] === 'saved' );
tick( $pay( 500, 1049.5 ) );
ok( 'the same figures save nothing', count( $o->saves ) === 1 );
tick( $pay( 0, 1549.5, 'unpaid' ) );
ok( 'a removed payment brings zero', $o->get_meta( 'cashflow_advance_amount' ) === '0.00' );
tick( $pay( null, 5 ) );
ok( 'half of the figures are refused', $outcome()['outcome'] === 'failed' && $o->get_meta( 'cashflow_cod_amount' ) === '1549.50' );
$both = [ 'courier_name' => 'PostEx', 'tracking_number' => 'T1', 'status' => 'Booked' ];
tick( $pay( 1, 1548.5, 'partial', $both ) ); tick( $pay( 2, 1547.5, 'partial', $both ) );
ok( 'the courier note is written once, not again with every payment', count( $o->notes ) === 1 );

echo "── the plugin loads it, and stops it when it is turned off\n";
$main = file_get_contents( __DIR__ . '/../woo-cashflow.php' );
ok( 'loaded', str_contains( $main, "'includes/class-orders.php'" ) && str_contains( $main, "'CashFlow_Orders'," ) );
ok( 'stopped, whatever page it was on', str_contains( $main, 'as_unschedule_all_actions( CashFlow_Orders::CHECK_HOOK, null, CashFlow_Orders::AS_GROUP )' ) );

summary();
}
