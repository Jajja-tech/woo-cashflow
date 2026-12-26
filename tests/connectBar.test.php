<?php
/** Is this shop connected, and what does the WordPress admin say about it? */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/support/adminStubs.php';
define( 'CASHFLOW_PLUGIN_FILE', dirname( __DIR__ ) . '/woo-cashflow.php' );
$GLOBALS['cf_user'] = 1;
$GLOBALS['cf_meta'] = [];     // user id => [ key => value ]
$GLOBALS['cf_screen'] = [ 'dashboard', '' ];
function plugin_basename( $f ) { return 'woo-cashflow/' . basename( $f ); }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function get_current_screen() { return (object) [ 'id' => $GLOBALS['cf_screen'][0], 'post_type' => $GLOBALS['cf_screen'][1] ]; }
function get_current_user_id() { return $GLOBALS['cf_user']; }
function get_user_option( $k ) { return $GLOBALS['cf_meta'][ $GLOBALS['cf_user'] ][ "wp_7_$k" ] ?? false; }
function update_user_option( $id, $k, $v ) { $GLOBALS['cf_meta'][ $id ][ "wp_7_$k" ] = $v; return true; }
function delete_metadata( $type, $id, $k, $v = '', $all = false ) {
    if ( 'user' !== $type || true !== $all ) { throw new RuntimeException( 'harness: only "for everybody" is modelled' ); }
    foreach ( $GLOBALS['cf_meta'] as &$m ) { unset( $m[ $k ] ); }
    return true;
}
$GLOBALS['wpdb'] = new class { public function get_blog_prefix() { return 'wp_7_'; } };
foreach ( [ 'icons', 'security', 'bar' ] as $c ) { require_once __DIR__ . "/../includes/class-$c.php"; }
require_once __DIR__ . '/../admin/class-admin.php';

$admin   = new CashFlow_Admin();
$bar     = fn() => cf_printed( [ $admin, 'connect_bar' ] );
$state   = fn() => CashFlow_Connection::state();
$answer  = fn( $status, $secret ) => CashFlow_Connection::note_answer( [ 'ok' => $status < 300 && $status > 0, 'status' => $status ], $secret );
$connect = function ( $secret ) {
    CF_TestState::$options['cashflow_connection_secret'] = $secret;
    CF_TestState::$options[ CASHFLOW_OPTION_KEY ] = [ 'connected' => true ];
    CashFlow_Connection::settled();
};
$dismiss = function ( $state ) use ( $admin ) {
    $_POST['state'] = $state;
    try { $admin->ajax_dismiss_bar(); } catch ( CF_JsonSent $e ) {}
    return $GLOBALS['cf_json']['success'];
};

echo "── what counts as connected\n";
ok( 'a new shop is not connected', 'not_connected' === $state() );
CF_TestState::$options[ CASHFLOW_OPTION_KEY ] = [ 'connected' => true ];
ok( 'the old flag without a secret is not a connection', 'not_connected' === $state() );
$connect( 'one' );
ok( 'set up: connected', 'connected' === $state() );
$answer( 0, 'one' ); $answer( 500, 'one' ); $answer( 403, 'one' );
ok( 'no reply, a server error or a 403 does not end it', 'connected' === $state() );
$answer( 401, 'one' );
ok( 'CashFlow answers 401: refused', 'refused' === $state() );
$answer( 0, 'one' );
ok( 'and stays refused while CashFlow is silent', 'refused' === $state() );
$answer( 200, 'one' );
ok( 'a good answer clears it', 'connected' === $state() );
$connect( 'two' );
$answer( 401, 'one' );
ok( 'a late answer about the old secret does not touch the new connection', 'connected' === $state() );

echo "── the bar\n";
ok( 'a connected shop sees none', '' === $bar() );
CF_TestState::$options = [];
$html = $bar();
ok( 'not connected: it asks to connect', str_contains( $html, 'Connect this shop to CashFlow' ) );
ok( 'the button opens the setup with this address', str_contains( $html, 'https://app.cashflow.pk/integrations?connectShop=https%3A%2F%2Fexample.test"' ), $html );
ok( 'WordPress places it with the notices', str_contains( $html, 'class="notice cf-bar' ) );
foreach ( [ [ 'plugins', '' ], [ 'edit-product', 'product' ], [ 'product_page_product_attributes', '' ], [ 'woocommerce_page_wc-orders', '' ], [ 'edit-shop_order', 'shop_order' ] ] as $s ) {
    $GLOBALS['cf_screen'] = $s;
    ok( "shown on $s[0]", '' !== $bar() );
}
foreach ( [ [ 'edit-post', 'post' ], [ 'page', 'page' ], [ 'users', '' ], [ 'toplevel_page_cashflow-sync', '' ] ] as $s ) {
    $GLOBALS['cf_screen'] = $s;
    ok( "not shown on $s[0]", '' === $bar() );
}
$GLOBALS['cf_screen'] = [ 'dashboard', '' ];
$GLOBALS['cf_can'] = false;
ok( 'not for people who cannot manage the shop', '' === $bar() );
ok( 'and they cannot dismiss it either', false === $dismiss( 'not_connected' ) );
$GLOBALS['cf_can'] = true;

echo "── dismissing\n";
ok( 'an unknown state is refused', false === $dismiss( 'connected' ) );
ok( 'it is saved', true === $dismiss( 'not_connected' ) );
ok( 'gone for this person', '' === $bar() );
$GLOBALS['cf_user'] = 2;
ok( 'still there for another', '' !== $bar() );
$GLOBALS['cf_user'] = 1;
$connect( 'three' );
$answer( 401, 'three' );
$html = $bar();
ok( 'a lost connection brings it back, in its own words', str_contains( $html, 'CashFlow no longer knows this shop' ) && str_contains( $html, 'Connect again' ) );
$dismiss( 'refused' );
ok( 'that one can be dismissed too', '' === $bar() );
$answer( 200, 'three' ); $answer( 401, 'three' );
ok( 'lost a second time: it comes back', '' !== $bar() );

echo "── menu and links\n";
$dot = new ReflectionMethod( 'CashFlow_Admin', 'menu_dot' );
$dot->setAccessible( true );
ok( 'a dot while not connected', str_contains( $dot->invoke( null ), 'Not connected' ) );
$answer( 200, 'three' );
ok( 'no dot when connected', '' === $dot->invoke( null ) );
ok( 'Settings comes before Deactivate', [ 'settings', 'deactivate' ] === array_keys( $admin->action_links( [ 'deactivate' => 'x' ] ) ) );
ok( 'hooked to this plugin\'s own row', isset( CF_TestState::$filters['plugin_action_links_woo-cashflow/woo-cashflow.php'] ) );

echo "── a shop that was just connected speaks at once\n";
require_once __DIR__ . '/../includes/class-sync-pull.php';
require_once __DIR__ . '/../includes/class-catalog.php';
require_once __DIR__ . '/../includes/class-rest.php';
$GLOBALS['cf_cron'] = [];
function esc_url_raw( $u ) { return $u; }
function current_time( $type ) { return '2026-12-26 17:03:03'; }
class WP_REST_Response { public function __construct( public $data, public $status ) {} }
function wp_schedule_single_event( $at, $hook, $args = [] ) { $GLOBALS['cf_cron'][] = [ $at <= time() ? 'due' : 'later', $hook, $args ]; return true; }
function spawn_cron() { $GLOBALS['cf_cron'][] = 'spawned'; return true; }
CF_TestState::$as_singles = [];
$body = [ 'store_id' => 's1', 'org_id' => 'o1', 'connection_secret' => 'sec' ];
$ask  = fn( $body ) => ( new CashFlow_REST() )->configure( new class( $body ) {
    public function __construct( private array $b ) {}
    public function get_param( $k ) { return $this->b[ $k ] ?? null; }
} );
$ask( [ 'store_id' => 's1' ] );
ok( 'a refused setup asks for nothing', [] === $GLOBALS['cf_cron'] && [] === CF_TestState::$as_singles );
$ask( $body );
$due = array_map( fn( $a ) => $a['timestamp'] <= time() ? $a['hook'] : 'later', array_values( CF_TestState::$as_singles ) );
ok( 'both jobs are due now', [ CashFlow_Sync_Pull::TICK_HOOK, CashFlow_Catalog::TICK_HOOK ] === $due );
ok( 'and WordPress works them off without waiting for a visitor', [ [ 'due', 'action_scheduler_run_queue', [ 'CashFlow' ] ], 'spawned' ] === $GLOBALS['cf_cron'] );

echo "── every notice uses the one bar\n";
$src = file_get_contents( __DIR__ . '/../woo-cashflow.php' ) . file_get_contents( __DIR__ . '/../admin/class-admin.php' );
ok( 'no plain WordPress notice is left', ! preg_match( '/<div class="(notice|error|updated)/', $src ) );
$html = cf_printed( fn() => CashFlow_Bar::show( [ 'title' => '<b>x', 'text' => '<script>', 'tone' => 'danger' ] ) );
ok( 'words are escaped', ! str_contains( $html, '<b>' ) && ! str_contains( $html, '<script>' ) );

summary();
