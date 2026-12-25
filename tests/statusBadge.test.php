<?php
/**
 * One list of status colours, read by every surface, with words that can be
 * read. Contrast is computed here, not trusted.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/support/adminStubs.php';
class WC_Test_Screen { public $post_type = 'shop_order'; public $id = 'woocommerce_page_wc-orders'; }
function get_current_screen() { return $GLOBALS['cf_screen'] ?? new WC_Test_Screen(); }
function wc_price( $a ) { return 'Rs' . number_format( (float) $a, 2 ); }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
class CF_ListOrder extends WC_Order {
    public function get_total() { return 1000; }
    public function get_order_number() { return 'ZEN-77'; }
}
foreach ( [ 'icons', 'badge', 'statuses', 'meta', 'advance' ] as $c ) { require_once __DIR__ . "/../includes/class-$c.php"; }

function luminance( string $hex ): float {
    $v = array_map( function ( $p ) { $c = hexdec( $p ) / 255; return $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4; }, str_split( substr( $hex, 1 ), 2 ) );
    return 0.2126 * $v[0] + 0.7152 * $v[1] + 0.0722 * $v[2];
}
function contrast( string $a, string $b ): float {
    $x = [ luminance( $a ), luminance( $b ) ]; rsort( $x );
    return ( $x[0] + 0.05 ) / ( $x[1] + 0.05 );
}

echo "── the shared colours\n";
$want = [
    '#15803d' => [ 'delivered', 'completed', 'paid' ],
    '#1d4ed8' => [ 'booked', 'processing', 'shipped', 'In transit' ],
    '#b45309' => [ 'returned', 'Returning', 'on-hold' ],
    '#b91c1c' => [ 'failed', 'Lost' ],
    '#4b5563' => [ 'pending', 'unbooked', 'cancelled', 'checkout-draft' ],
];
foreach ( $want as $hex => $list ) {
    $wrong = array_filter( $list, fn( $s ) => CashFlow_Badge::text_color( $s ) !== $hex );
    ok( implode( ', ', $list ) . " are $hex", ! $wrong, implode( ', ', $wrong ) );
}
$low = array_filter( array_keys( CashFlow_Badge::STATUSES ), fn( $s ) => contrast( CashFlow_Badge::text_color( $s ), CashFlow_Badge::background( $s ) ) < 4.5 );
ok( 'every status word reaches 4.5 to 1 on its own tint', ! $low, implode( ', ', $low ) );
$no_icon = array_filter( CashFlow_Badge::STATUSES, fn( $s ) => '' === cf_icon( $s[1] ) );
ok( 'every status has an icon that exists', ! $no_icon, implode( ', ', array_keys( $no_icon ) ) );

echo "── every status the plugin knows is on the list\n";
$courier = ( new ReflectionProperty( 'CashFlow_Meta', 'statuses' ) );  $courier->setAccessible( true );
$payment = ( new ReflectionProperty( 'CashFlow_Advance', 'statuses' ) ); $payment->setAccessible( true );
$all     = array_merge( array_keys( CashFlow_Statuses::STATUSES ), array_keys( $courier->getValue() ), array_keys( $payment->getValue() ) );
$missing = array_filter( $all, fn( $s ) => ! isset( CashFlow_Badge::STATUSES[ CashFlow_Badge::key( $s ) ] ) );
ok( 'order, courier and payment statuses', ! $missing, implode( ', ', $missing ) );

echo "── order statuses in the list keep their word\n";
$GLOBALS['pagenow'] = 'admin.php'; $_GET = [ 'page' => 'wc-orders' ];
$css = cf_printed( fn() => ( new CashFlow_Statuses() )->admin_css() );
ok( 'the word is not pushed off the page', ! str_contains( $css, 'text-indent' ) );
ok( 'the icon sits before it', str_contains( $css, '.order-status.status-completed::before { content:"\\e015"; }' ) );
ok( 'in the shared colour', str_contains( $css, '.order-status.status-completed { color:#15803d' ) );

echo "── courier and payment columns\n";
function column( array $meta ): string {
    return cf_printed( fn() => ( new CashFlow_Meta() )->render_tracking_column_hpos( 'cashflow_courier', new CF_ListOrder( 77, $meta ) ) );
}
$h = column( [ '_cashflow_courier_name' => 'M&P', '_cashflow_tracking_number' => 'T1', '_cashflow_courier_status' => 'Out for delivery' ] );
ok( 'courier: name, readable word, shared colour, icon', str_contains( $h, 'M&amp;P' ) && str_contains( $h, '>Out for Delivery<' ) && str_contains( $h, 'cf-badge-info' ) && str_contains( $h, '<svg' ), $h );
ok( 'the copy control is a button', str_starts_with( $h, '<button type="button"' ) );
ok( 'an order with no courier says Unassigned once', 1 === substr_count( strip_tags( column( [] ) ), 'Unassigned' ) );
ok( 'a preferred courier with no booking says Unbooked', str_contains( column( [ '_cashflow_courier_name' => 'TCS' ] ), '>Unbooked<' ) );
ok( 'a word this version does not know is still readable', str_contains( column( [ '_cashflow_courier_status' => 'at_hub' ] ), '>At hub<' ) );
$h = column( [ '_cashflow_courier_name' => '<img src=x onerror=alert(1)>', '_cashflow_tracking_number' => '1' ] );
preg_match( '/data-tip="([^"]*)"/', $h, $tip );
ok( 'a saved value cannot put HTML in the page or the tooltip', ! str_contains( $h, '<img' ) && ! str_contains( html_entity_decode( $tip[1], ENT_QUOTES ), '<img' ), $h );
$h = cf_printed( fn() => ( new CashFlow_Advance() )->render_column( 'cashflow_payment', new CF_ListOrder( 77, [ 'cashflow_advance_amount' => '1000' ] ) ) );
ok( 'payment: the same badge and the same tooltip', str_contains( $h, 'cf-badge cf-badge-success tips' ) && str_contains( $h, '>Paid<' ) && str_contains( $h, 'data-tip=' ), $h );

echo "── the courier filter\n";
function query_for( string $filter ): array {
    $_GET = [ 'cf_courier_filter' => $filter ];
    return ( new CashFlow_Meta() )->apply_courier_filter( [] )['meta_query'][0];
}
/** Answers a meta_query the way WordPress does, for the comparisons the filter uses. */
function matches( array $q, array $meta ): bool {
    if ( ! isset( $q['key'] ) ) {
        $or = 'OR' === $q['relation']; unset( $q['relation'] );
        foreach ( $q as $part ) { if ( matches( $part, $meta ) === $or ) { return $or; } }
        return ! $or;
    }
    if ( 'NOT EXISTS' === $q['compare'] ) { return ! array_key_exists( $q['key'], $meta ); }
    if ( 'IN' === $q['compare'] ) { return array_key_exists( $q['key'], $meta ) && in_array( $meta[ $q['key'] ], $q['value'], true ); }
    throw new RuntimeException( 'not modelled: ' . $q['compare'] );
}
$n = '_cashflow_courier_name'; $s = '_cashflow_courier_status';
$q = query_for( 'unassigned' );
ok( 'Unassigned finds an order that never had a courier', matches( $q, [] ) );
ok( 'and one that was unassigned', matches( $q, [ $n => '', $s => 'unassigned' ] ) );
ok( 'but not a booked one, or one with only a preferred courier', ! matches( $q, [ $n => 'TCS', $s => 'Booked' ] ) && ! matches( $q, [ $n => 'TCS' ] ) );
ok( 'M&P finds the name CashFlow saves and the old one', matches( query_for( 'M&P' ), [ $n => 'M&P' ] ) && matches( query_for( 'M&P' ), [ $n => 'MNP' ] ) );
$_GET = [ 'cf_courier_filter' => 'M&P' ];
$h = cf_printed( fn() => ( new CashFlow_Meta() )->render_courier_filter() );
ok( 'the list is grouped, labelled and keeps the choice', 2 === substr_count( $h, '<optgroup' ) && str_contains( $h, 'aria-label=' ) && str_contains( $h, 'value="M&amp;P" selected' ), $h );

echo "── the badge styles stay on our screens\n";
$_GET = [ 'page' => 'wc-orders' ];
ok( 'printed on the orders list', str_contains( cf_printed( [ 'CashFlow_Badge', 'print_css' ] ), '.cf-badge' ) );
$_GET = []; $GLOBALS['cf_screen'] = new WC_Test_Screen(); $GLOBALS['cf_screen']->post_type = 'page';
ok( 'not printed on other admin pages', '' === cf_printed( [ 'CashFlow_Badge', 'print_css' ] ) );

summary();
