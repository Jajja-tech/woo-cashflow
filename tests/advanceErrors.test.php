<?php
/**
 * A payment whose result is unknown must say so plainly. Showing the raw
 * connection error, or claiming nothing was saved, leads the owner to enter
 * the same money twice.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/support/adminStubs.php';
require_once __DIR__ . '/../includes/class-icons.php';
if ( file_exists( __DIR__ . '/../includes/class-badge.php' ) ) { require_once __DIR__ . '/../includes/class-badge.php'; }
require_once __DIR__ . '/../includes/class-advance.php';

const ADD = '/plugin/orders/77/advance-payments';

function answer( string $handler, string $endpoint, array $response, array $post = [] ): string {
    CF_TestState::reset();
    CF_TestState::$options['cashflow_connection_secret'] = 's3cret';
    CF_TestState::$orders[77] = new WC_Order( 77 );
    CF_TestState::$api_responses[ $endpoint ] = [ $response ];
    $_POST = $post + [ 'order_id' => '77', 'amount' => '500', 'account_id' => 'acc', 'payment_id' => 'p1' ];
    $GLOBALS['cf_json'] = null;
    try { ( new CashFlow_Advance() )->$handler(); } catch ( CF_JsonSent $e ) {}
    return (string) ( $GLOBALS['cf_json']['data']['message'] ?? '' );
}
function warns( string $m ): bool {
    return str_contains( $m, 'may already be saved' ) && str_contains( $m, 'before you' )
        && ! preg_match( '/cURL|HTTP|Nothing was/', $m );
}
$raw     = 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received';
$timeout = [ 'ok' => false, 'status' => 0, 'error' => $raw, 'data' => null ];

echo "── the result is unknown\n";
$m = answer( 'ajax_add', ADD, $timeout );
ok( 'a timeout on add shows the safety warning', warns( $m ), $m );
ok( 'the technical reason is kept in the log', str_contains( (string) ( CF_TestState::$log[0]['message'] ?? '' ), 'cURL error 28' ) );
$m = answer( 'ajax_edit', '/plugin/advance-payments/p1', $timeout );
ok( 'a timeout on edit too', warns( $m ), $m );
$m = answer( 'ajax_delete', '/plugin/advance-payments/p1', $timeout );
ok( 'a timeout on delete too', warns( $m ), $m );
foreach ( [ 408, 500, 502, 504 ] as $code ) {
    $m = answer( 'ajax_add', ADD, [ 'ok' => false, 'status' => $code, 'data' => null ] );
    ok( "HTTP $code is unknown as well", warns( $m ), $m );
}
$m = answer( 'ajax_add', ADD, [ 'ok' => false, 'status' => 500, 'data' => [ 'error' => 'relation "x" does not exist' ] ] );
ok( 'a server fault never shows its own technical text', warns( $m ), $m );

echo "── the result is known\n";
$m = answer( 'ajax_add', ADD, [ 'ok' => false, 'status' => 422, 'data' => [ 'error' => 'Advance is more than the order total' ] ] );
ok( 'a refusal shows CashFlow\'s own reason', 'Advance is more than the order total' === $m, $m );
$m = answer( 'ajax_add', ADD, [ 'ok' => false, 'status' => 404, 'data' => null ] );
ok( 'an order CashFlow does not have: nothing was saved', str_contains( $m, 'Nothing was saved' ), $m );

echo "── a broken connection names the real place to fix it\n";
$m = answer( 'ajax_add', ADD, [ 'ok' => false, 'status' => 401, 'data' => null ] );
ok( 'refused connection: Integrations page', str_contains( $m, 'Integrations' ) && ! str_contains( $m, 'Settings' ), $m );
CF_TestState::reset();
CF_TestState::$orders[77] = new WC_Order( 77 );
try { ( new CashFlow_Advance() )->ajax_add(); } catch ( CF_JsonSent $e ) {}
$m = (string) $GLOBALS['cf_json']['data']['message'];
ok( 'not connected: Integrations page', str_contains( $m, 'Integrations' ) && ! str_contains( $m, 'Settings' ), $m );

summary();
