<?php
/**
 * bin/publish-release.sh offers a version to every shop. It is run here for
 * real, with a stand-in for GitHub's `gh` that notes what it was asked and
 * keeps the zip it was given.
 */

require_once __DIR__ . '/bootstrap.php';

function publish( array $published, $api_works = true, $assets = "woo-cashflow.zip\n" ) {
    $dir = sys_get_temp_dir() . '/cf-publish-' . getmypid() . '-' . mt_rand();
    mkdir( $dir );
    file_put_contents( "$dir/tags", $published ? implode( "\n", $published ) . "\n" : '' );
    file_put_contents( "$dir/assets", $assets );
    file_put_contents( "$dir/gh", "#!/usr/bin/env bash\n"
        . 'if [ "$1" = api ]; then ' . ( $api_works ? "case \"\$*\" in */releases/tags/*) cat '$dir/assets';; *) cat '$dir/tags';; esac" : 'exit 1' ) . "\n"
        . "else echo \"\$*\" >> '$dir/asked'; for a in \"\$@\"; do case \"\$a\" in *.zip) cp \"\$a\" '$dir/given.zip';; esac; done; fi\n" );
    // The tag is fetched from GitHub there. Here it is the commit at hand.
    file_put_contents( "$dir/git", "#!/usr/bin/env bash\n[ \"\$1\" = fetch ] && exit 0\n"
        . "exec " . escapeshellarg( trim( shell_exec( 'command -v git' ) ) ) . " \"\${@/#v" . CASHFLOW_VERSION . "/HEAD}\"\n" );
    chmod( "$dir/git", 0755 );
    chmod( "$dir/gh", 0755 );
    $env = 'PATH=' . escapeshellarg( $dir . ':' . getenv( 'PATH' ) ) . ' GITHUB_REPOSITORY=o/r GITHUB_SHA=abc123';
    exec( "$env " . escapeshellarg( dirname( __DIR__ ) . '/bin/publish-release.sh' ) . ' 2>&1', $out, $code );
    $asked = is_file( "$dir/asked" ) ? trim( file_get_contents( "$dir/asked" ) ) : '';
    $files = [];
    if ( is_file( "$dir/given.zip" ) ) exec( 'unzip -Z1 ' . escapeshellarg( "$dir/given.zip" ), $files );
    array_map( 'unlink', glob( "$dir/*" ) );
    rmdir( $dir );
    return [ 'code' => $code, 'asked' => $asked, 'out' => implode( "\n", $out ), 'files' => $files ];
}

$v = CASHFLOW_VERSION;

echo "── a new version is published once, from the commit on main\n";
$r = publish( [ 'v6.15.0', 'v6.13.0' ] );
ok( 'it is published', 0 === $r['code'], $r['out'] );
ok( 'from exactly this commit, as the latest', 1 === preg_match( "~^release create v$v \S+/woo-cashflow\.zip --repo o/r --target abc123 --latest~", $r['asked'] ), $r['asked'] );
ok( 'with its own notes, which exist', false !== strpos( $r['asked'], "docs/releases/$v.md" ) && is_file( dirname( __DIR__ ) . "/docs/releases/$v.md" ), "write docs/releases/$v.md" );
ok( 'the first release of all works too', 0 === publish( [] )['code'] );

echo "── the zip in it installs as the plugin a shop already knows\n";
ok( 'the plugin file is where WordPress looks', in_array( 'woo-cashflow/woo-cashflow.php', $r['files'], true ) );
ok( 'everything is in the one folder', $r['files'] && ! preg_grep( '~^woo-cashflow/~', $r['files'], PREG_GREP_INVERT ) );
ok( 'the updater is in it', in_array( 'woo-cashflow/includes/updates.php', $r['files'], true ) );
ok( 'tests and our own notes are not', ! preg_grep( '~^woo-cashflow/(tests|docs|bin|\.|CLAUDE)~', $r['files'] ) );

echo "── a release that went out without its zip gets it, and nothing else changes\n";
$r2 = publish( [ "v$v", 'v6.15.0' ], true, '' );
ok( 'the zip is added to that release', 0 === $r2['code'] && 1 === preg_match( "~^release upload v$v \S+/woo-cashflow\.zip --repo o/r$~", $r2['asked'] ), $r2['asked'] . $r2['out'] );
ok( 'and it is the same plugin', $r2['files'] === $r['files'] );

echo "── and otherwise nothing is\n";
$r = publish( [ "v$v", 'v6.15.0' ] );
ok( 'a version that is out already is left alone', 0 === $r['code'] && '' === $r['asked'], $r['out'] );
$r = publish( [ 'v99.0.0' ] );
ok( 'a lower version than the shops have is refused', 0 !== $r['code'] && '' === $r['asked'], $r['out'] );
$r = publish( [], false );
ok( 'when GitHub does not answer, nothing is published', 0 !== $r['code'] && '' === $r['asked'], $r['out'] );

summary();
