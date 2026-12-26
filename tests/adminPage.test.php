<?php
/** The plugin's own page, drawn for real: plain words, true times, no raw event keys. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/support/adminStubs.php';
require_once __DIR__ . '/support/realPlugin.php';
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, (array) $args ); }
function wp_date( $format, $ts ) { return ( new DateTime( '@' . $ts ) )->setTimezone( new DateTimeZone( 'Asia/Karachi' ) )->format( $format ); }
function get_gmt_from_date( $d ) { return $d ? gmdate( 'Y-m-d H:i:s', strtotime( $d . ' +0500' ) ) : ''; }
foreach ( [ 'icons', 'badge', 'security' ] as $c ) { require_once __DIR__ . "/../includes/class-$c.php"; }
require_once __DIR__ . '/../admin/class-admin.php';

$pull = [ 'available' => true, 'scheduled' => true, 'last_poll_at' => gmdate( 'c', time() - 60 ), 'last_ack_outcome' => 'applied', 'applied_count' => 3, 'last_error' => '' ];
$cat  = [ 'available' => true, 'scheduled' => true, 'table_ready' => true, 'pending' => 0, 'parked' => 0, 'parked_ids' => [], 'last_send_at' => '2026-09-19T10:00:00Z',
          'sent_count' => 9, 'last_warnings' => 0, 'last_list_text' => 'Complete: CashFlow matches the shop', 'site_refusal' => null, 'not_connected' => false, 'last_error' => '' ];

echo "── one plain health line for each area\n";
$word = fn( $h ) => $h['word'];
ok( 'orders: checked a minute ago is Working', 'Working' === $word( CashFlow_Admin::orders_health( $pull ) ) );
ok( 'orders: silent for an hour is Late', 'Late' === $word( CashFlow_Admin::orders_health( [ 'last_poll_at' => gmdate( 'c', time() - 3600 ) ] + $pull ) ) );
ok( 'orders: never checked is Starting', 'Starting' === $word( CashFlow_Admin::orders_health( [ 'last_poll_at' => null ] + $pull ) ) );
ok( 'orders: no scheduler is Not working', 'Not working' === $word( CashFlow_Admin::orders_health( [ 'available' => false ] + $pull ) ) );
ok( 'products: all well is Working', 'Working' === $word( CashFlow_Admin::products_health( $cat ) ) );
ok( 'products: a refused connection is Not working', 'Not working' === $word( CashFlow_Admin::products_health( [ 'not_connected' => true ] + $cat ) ) );
ok( 'products: set aside products need a look', 'Needs a look' === $word( CashFlow_Admin::products_health( [ 'parked' => 2 ] + $cat ) ) );
ok( 'times are the store\'s own', '19 Sep 2026 3:00 pm' === CashFlow_Admin::store_time( '2026-09-19T10:00:00Z' ), CashFlow_Admin::store_time( '2026-09-19T10:00:00Z' ) );
ok( 'no time yet says so', 'Not yet' === CashFlow_Admin::store_time( '' ) );

echo "── activity rows\n";
$row = CashFlow_Admin::log_row( (object) [ 'event_type' => 'sync_pull_ack', 'object_type' => 'order', 'object_id' => '12', 'status' => 'error', 'message' => 'm', 'happened' => '1789812000' ] );
ok( 'event and order in words', $row['event'] === 'Reply to CashFlow' && $row['item'] === 'Order #12' && $row['ok'] === false && $row['time'] === '19 Sep 2026 3:00 pm', json_encode( $row ) );
$src = '';
foreach ( glob( __DIR__ . '/../{includes,admin}/*.php', GLOB_BRACE ) as $f ) { $src .= file_get_contents( $f ); }
$src .= file_get_contents( __DIR__ . '/../woo-cashflow.php' );
preg_match_all( "/(?:CashFlow_Plugin|self)::log\\(\\s*'(\\w+)'/", $src, $m );
$raw = array_diff( array_unique( $m[1] ), array_keys( CashFlow_Admin::LOG_EVENTS ) );
ok( 'every event the plugin logs has words', count( $m[1] ) > 10 && ! $raw, implode( ', ', $raw ) );

echo "── the page\n";
class CashFlow_Sync_Pull { public static function status_summary() { return $GLOBALS['pull']; } }
class CashFlow_Catalog { public static function status_summary() { return $GLOBALS['cat']; } }
CF_TestState::$options['cashflow_connection_secret'] = 'sec-1';
CF_TestState::$options[ CASHFLOW_OPTION_KEY ] = [ 'connected' => true, 'store_id' => 's-1', 'store_url' => 'https://example.test', 'connected_at' => '2026-09-19 15:00:00' ];
cf_load_real_plugin();
// The view reads settings through the recorder class, which has none of its own.
$view = str_replace( 'CashFlow_Plugin::', 'CF_Real_Plugin::', file_get_contents( __DIR__ . '/../admin/views/settings.php' ) );
$html = cf_printed( function () use ( $view ) { eval( '?>' . $view ); } );
if ( getenv( 'CF_DUMP' ) ) { file_put_contents( getenv( 'CF_DUMP' ), $html ); }
ok( 'the connected time is not shifted', str_contains( $html, '19 Sep 2026 3:00 pm' ) );
preg_match( '/id="cf-panel-store".*?id="cf-panel-activity"/s', $html, $store );
ok( 'the first tab has no developer words', ! preg_match( '/UTC|REST|wp-json|Pull|outcome|Action Scheduler|meta/', strip_tags( $store[0] ) ), strip_tags( $store[0] ) );
preg_match_all( '/aria-controls="([^"]+)"/', $html, $c );
ok( 'every tab opens a panel that exists', 3 === count( $c[1] ) && ! array_filter( $c[1], fn( $id ) => ! str_contains( $html, 'id="' . $id . '" role="tabpanel"' ) ) );
ok( 'admin notices have their own place', str_contains( $html, 'wp-header-end' ) );
CF_TestState::$options = [];
$html = cf_printed( function () use ( $view ) { eval( '?>' . $view ); } );
if ( getenv( 'CF_DUMP' ) ) { file_put_contents( getenv( 'CF_DUMP' ) . '.off', $html ); }
ok( 'not connected: says so and links to Integrations', str_contains( $html, 'Not connected' ) && str_contains( $html, 'app.cashflow.pk/integrations' ) );

CF_TestState::$options = [ 'cashflow_connection_secret' => 'sec-1', CASHFLOW_OPTION_KEY => [ 'connected' => true ] ];
CashFlow_Connection::note_answer( [ 'ok' => false, 'status' => 401 ], 'sec-1' );
$html = cf_printed( function () use ( $view ) { eval( '?>' . $view ); } );
ok( 'refused by CashFlow: it no longer says Connected', str_contains( $html, 'CashFlow no longer knows this shop' ) && ! str_contains( $html, 'Connected store' ) );

summary();
