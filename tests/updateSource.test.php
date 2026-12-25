<?php
/**
 * UPDATES COME FROM GITHUB RELEASES, AND FROM NOTHING ELSE.
 *
 * The update library asks GitHub three questions in turn: the latest release,
 * then the highest tag, then a branch. It moves on whenever one gives no
 * answer, and "GitHub did not reply" looks the same as "there is no release".
 * So with the library's defaults, one failed request on a shop could install
 * whatever was on the main branch at that moment.
 *
 * Runs the REAL bundled library and the REAL cf_build_update_checker(); only
 * the network is faked. The last check runs the library WITHOUT our rule, to
 * prove that these answers would reach the branch if the rule went missing.
 */

require_once __DIR__ . '/bootstrap.php';

define( 'WP_PLUGIN_DIR', dirname( __DIR__, 2 ) );
define( 'WPMU_PLUGIN_DIR', '/nowhere/mu-plugins' );
defined( 'WP_DEBUG' ) || define( 'WP_DEBUG', false );

// What the library needs from WordPress beyond bootstrap.php.
function apply_filters( $hook, $value, ...$args ) {
    foreach ( CF_TestState::$filters[ $hook ] ?? [] as $cb ) $value = $cb( $value, ...$args );
    return $value;
}
function do_action( $hook, ...$args ) {}
function did_action( $hook ) { return 0; }
function remove_action( $hook, $cb, $prio = 10 ) { return true; }
function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function register_deactivation_hook( $file, $cb ) {}
function wp_next_scheduled( $hook ) { return 1; }
function wp_doing_cron() { return true; }
function add_query_arg( $params, $url ) { return $url . '?' . http_build_query( $params ); }
function get_available_languages() { return []; }
function wp_get_installed_translations( $type ) { return []; }
function _cleanup_header_comment( $s ) { return trim( preg_replace( '~\s*(?:\*/|\?>).*~', '', $s ) ); }
function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
function plugins_url( $path = '', $file = '' ) { return 'https://example.test/wp-content/plugins'; }
function get_plugin_data( $file, $markup = true, $translate = true ) { return [ 'Name' => 'Woo Sync', 'Version' => CASHFLOW_VERSION ]; }
function wp_remote_get( $url, $args = [] ) {
    CF_Github::$asked[] = $url;
    foreach ( CF_Github::$answers as $part => $body ) {
        if ( strpos( $url, $part ) !== false ) return [ 'code' => 200, 'body' => json_encode( $body ) ];
    }
    return [ 'code' => 404, 'body' => '' ];
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

/** GitHub: a URL part => the JSON it answers. Anything else is a 404. */
class CF_Github {
    public static array $answers = [];
    public static array $asked   = [];
    public static function file( string $version ): array {
        return [ 'encoding' => 'base64', 'content' => base64_encode( "<?php\n/**\n * Plugin Name: Woo Sync\n * Version: $version\n */" ) ];
    }
    public static function set( array $answers ): void { self::$answers = $answers; self::$asked = []; }
    public static function asked( string $part ): bool {
        return (bool) array_filter( self::$asked, fn( $u ) => strpos( $u, $part ) !== false );
    }
}

require_once CASHFLOW_PLUGIN_DIR . 'includes/updates.php';

$plugin_file = CASHFLOW_PLUGIN_DIR . 'woo-cashflow.php';
$checker     = cf_build_update_checker( $plugin_file );

$tag    = [ [ 'name' => 'v99.1.0', 'zipball_url' => 'https://api.github.test/zip/v99.1.0' ] ];
$branch = [ 'name' => 'main', 'commit' => [ 'commit' => [ 'author' => [ 'date' => '2026-12-25' ] ] ] ];

echo "── a release is offered, and its own zip is what gets downloaded\n";
CF_Github::set( [
    '/releases/latest' => [
        'tag_name' => 'v99.0.0', 'zipball_url' => 'https://api.github.test/zip/v99.0.0', 'created_at' => '2026-12-25',
        'draft' => false, 'prerelease' => false, 'body' => 'What changed',
        'assets' => [],
    ],
    '/contents/woo-cashflow.php?ref=v99.0.0' => CF_Github::file( '99.0.0' ),
    '/tags'          => $tag,
    '/branches/main' => $branch,
] );
$update = $checker->requestUpdate();
ok( 'the released version is offered', $update && $update->version === '99.0.0', var_export( $update->version ?? null, true ) );
ok( 'the zip is the release\'s', $update && $update->download_url === 'https://api.github.test/zip/v99.0.0' );
ok( 'neither tags nor a branch were asked about', ! CF_Github::asked( '/tags' ) && ! CF_Github::asked( '/branches/' ) );

echo "\n── the version offered is the one in the released file, not the tag's name\n";
CF_Github::$answers['/contents/woo-cashflow.php?ref=v99.0.0'] = CF_Github::file( '98.0.0' );
$update = $checker->requestUpdate();
ok( 'a tag that disagrees with the header loses', $update && $update->version === '98.0.0' );

echo "\n── no release (or GitHub not answering): nothing is offered\n";
$no_release = [
    '/tags' => $tag, '/branches/' => $branch,
    '/contents/woo-cashflow.php' => CF_Github::file( '99.1.0' ),
];
CF_Github::set( $no_release );
ok( 'no update, though a newer tag and branch exist', $checker->requestUpdate() === null );
ok( 'neither was even asked about', ! CF_Github::asked( '/tags' ) && ! CF_Github::asked( '/branches/' ) );

echo "\n── the zip lands in the folder the plugin is installed in\n";
$dir = ( fn() => $this->directoryName )->call( $checker );
ok( 'the folder the library renames an unpacked zip to is the installed one', $dir === basename( rtrim( CASHFLOW_PLUGIN_DIR, '/' ) ), $dir );

echo "\n── without our rule the same silence reaches the branch (what 6.11.0 does)\n";
CF_TestState::$filters = [];
$old = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
    'https://github.com/Jajja-tech/woo-cashflow/', $plugin_file, 'woo-cashflow' );
$old->setBranch( 'main' );
CF_Github::set( $no_release );
$update = $old->requestUpdate();
ok( '6.11.0 falls to the highest tag', $update && $update->download_url === 'https://api.github.test/zip/v99.1.0' );
unset( CF_Github::$answers['/tags'] );
$update = $old->requestUpdate();
ok( 'and with no tag, to main', $update && substr( $update->download_url, -13 ) === '/zipball/main', $update->download_url ?? '' );

summary();
