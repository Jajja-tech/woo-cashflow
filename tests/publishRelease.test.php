<?php
/**
 * bin/publish-release.sh offers a version to every shop. It is run here for
 * real, with a stand-in for GitHub's `gh` that notes what it was asked.
 */

require_once __DIR__ . '/bootstrap.php';

function publish( array $published, $api_works = true ) {
    $dir = sys_get_temp_dir() . '/cf-publish-' . getmypid() . '-' . mt_rand();
    mkdir( $dir );
    file_put_contents( "$dir/tags", $published ? implode( "\n", $published ) . "\n" : '' );
    file_put_contents( "$dir/gh", "#!/usr/bin/env bash\nif [ \"\$1\" = api ]; then " . ( $api_works ? "cat '$dir/tags'" : 'exit 1' ) . "; else echo \"\$*\" >> '$dir/asked'; fi\n" );
    chmod( "$dir/gh", 0755 );
    $env = 'PATH=' . escapeshellarg( $dir . ':' . getenv( 'PATH' ) ) . ' GITHUB_REPOSITORY=o/r GITHUB_SHA=abc123';
    exec( "$env " . escapeshellarg( dirname( __DIR__ ) . '/bin/publish-release.sh' ) . ' 2>&1', $out, $code );
    $asked = is_file( "$dir/asked" ) ? trim( file_get_contents( "$dir/asked" ) ) : '';
    array_map( 'unlink', glob( "$dir/*" ) );
    rmdir( $dir );
    return [ 'code' => $code, 'asked' => $asked, 'out' => implode( "\n", $out ) ];
}

$v = CASHFLOW_VERSION;

echo "── a new version is published once, from the commit on main\n";
$r = publish( [ 'v6.15.0', 'v6.13.0' ] );
ok( 'it is published', 0 === $r['code'], $r['out'] );
ok( 'from exactly this commit, as the latest', false !== strpos( $r['asked'], "release create v$v --repo o/r --target abc123 --latest" ), $r['asked'] );
ok( 'with its own notes, which exist', false !== strpos( $r['asked'], "docs/releases/$v.md" ) && is_file( dirname( __DIR__ ) . "/docs/releases/$v.md" ), "write docs/releases/$v.md" );
ok( 'the first release of all works too', 0 === publish( [] )['code'] );

echo "── and otherwise nothing is\n";
$r = publish( [ "v$v", 'v6.15.0' ] );
ok( 'a version that is out already is left alone', 0 === $r['code'] && '' === $r['asked'], $r['out'] );
$r = publish( [ 'v99.0.0' ] );
ok( 'a lower version than the shops have is refused', 0 !== $r['code'] && '' === $r['asked'], $r['out'] );
$r = publish( [], false );
ok( 'when GitHub does not answer, nothing is published', 0 !== $r['code'] && '' === $r['asked'], $r['out'] );

summary();
