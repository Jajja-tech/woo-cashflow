<?php
/** The WP-admin functions the order screens call, for the tests that draw or save one. */
$GLOBALS['cf_can'] = true;
$GLOBALS['cf_json'] = null;
class CF_JsonSent extends Exception {}
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function absint( $v ) { return abs( (int) $v ); }
function current_user_can( $cap ) { return $GLOBALS['cf_can']; }
function check_ajax_referer( $action, $key ) { return true; }
function wp_create_nonce( $action ) { return 'nonce-' . $action; }
function wp_verify_nonce( $nonce, $action ) { return 'nonce-' . $action === $nonce; }
function wp_nonce_field( $action, $name ) { echo '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">'; }
function selected( $a, $b, $echo = true ) { return (string) $a === (string) $b ? ' selected="selected"' : ''; }
function wp_kses_post( $s ) { return $s; }
function wc_format_decimal( $v, $dp = 2 ) { return number_format( (float) $v, $dp, '.', '' ); }
function wp_generate_password( $n, $special = true ) { return str_repeat( 'x', $n ); }
function wp_send_json_error( $data, $status = 200 ) { $GLOBALS['cf_json'] = [ 'success' => false, 'data' => $data, 'status' => $status ]; throw new CF_JsonSent(); }
function wp_send_json_success( $data ) { $GLOBALS['cf_json'] = [ 'success' => true, 'data' => $data, 'status' => 200 ]; throw new CF_JsonSent(); }

/** Runs $fn and returns what it printed. */
function cf_printed( callable $fn ): string { ob_start(); $fn(); return (string) ob_get_clean(); }

/** Every field a browser would post from this HTML, untouched. */
function cf_form_values( string $html ): array {
    $d = new DOMDocument();
    @$d->loadHTML( '<?xml encoding="utf-8"?><form>' . $html . '</form>' );
    $out = [];
    foreach ( $d->getElementsByTagName( 'input' ) as $i ) {
        if ( $i->getAttribute( 'name' ) ) { $out[ $i->getAttribute( 'name' ) ] = $i->getAttribute( 'value' ); }
    }
    foreach ( $d->getElementsByTagName( 'select' ) as $s ) {
        $pick = null;
        foreach ( $s->getElementsByTagName( 'option' ) as $o ) {
            if ( null === $pick || $o->hasAttribute( 'selected' ) ) { $pick = $o->getAttribute( 'value' ); }
        }
        $out[ $s->getAttribute( 'name' ) ] = (string) $pick;
    }
    return $out;
}
