<?php
/**
 * Where plugin updates come from: GitHub releases, and nothing else.
 *
 * How to ship a version: docs/releasing.md.
 */

defined( 'ABSPATH' ) || exit;

/**
 * The bundled Plugin Update Checker, set to offer released versions only.
 *
 * Left alone, the library looks for a release, then for the highest tag, then
 * at a branch, and moves on whenever one gives no answer. A failed request
 * counts as no answer, so a shop could be handed whatever was on a branch at
 * that moment. Here only the release question is kept: no release, or no reply,
 * means no update until the next check.
 *
 * @param string $plugin_file The main plugin file.
 * @return object The library's update checker.
 */
function cf_build_update_checker( $plugin_file ) {
    require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';

    $checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
        'https://github.com/Jajja-tech/woo-cashflow/',
        $plugin_file,
        'woo-cashflow'
    );
    $checker->addFilter( 'vcs_update_detection_strategies', function ( $strategies ) {
        // The key is the library's Vcs\Api::STRATEGY_LATEST_RELEASE.
        return array_intersect_key( $strategies, [ 'latest_release' => true ] );
    } );

    return $checker;
}
