<?php
/**
 * The two Sync Settings switches never did anything: no code read them. They
 * are gone, and so is what older versions stored for them.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/support/realPlugin.php';
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, (array) $args ); }
cf_load_real_plugin();

echo "── the stored switches are removed, the connection is not\n";
$old = [ 'store_id' => 's1', 'org_id' => 'g1', 'connected' => true, 'connected_at' => '2026-01-01 10:00:00',
         'store_url' => 'https://example.test', 'sync_courier_meta' => false, 'bidirectional' => false ];
CF_TestState::$options[ CASHFLOW_OPTION_KEY ] = $old;
CF_Real_Plugin::remove_retired_settings();
ok( 'both are gone and everything else is kept',
    CF_TestState::$options[ CASHFLOW_OPTION_KEY ] === array_slice( $old, 0, 5, true ), json_encode( CF_TestState::$options[ CASHFLOW_OPTION_KEY ] ) );
CF_TestState::reset();
CF_Real_Plugin::remove_retired_settings();
ok( 'a site that never saved settings gets no option written', CF_TestState::$options === [] );
$d = CF_Real_Plugin::get_settings();
ok( 'the defaults do not bring them back', ! isset( $d['sync_courier_meta'] ) && ! isset( $d['bidirectional'] ) );

echo "── nothing in the plugin mentions them but the clean up\n";
$hits = [];
foreach ( [ 'admin/class-admin.php', 'admin/views/settings.php', 'assets/admin.js', 'assets/admin.css', ...array_map( fn( $f ) => 'includes/' . basename( $f ), glob( __DIR__ . '/../includes/*.php' ) ) ] as $f ) {
    if ( preg_match( '/sync_courier_meta|bidirectional|cashflow_save_settings|cf-switch|cf-toggle/', (string) file_get_contents( __DIR__ . '/../' . $f ) ) ) { $hits[] = $f; }
}
ok( 'no screen, script or handler is left', ! $hits, implode( ', ', $hits ) );

summary();
