<?php
/**
 * Pressing Update on an order must not touch its courier, tracking number or
 * courier status unless the person changed one of them. Every case draws the
 * real box and posts back the real fields, as a browser does.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/support/adminStubs.php';
require_once __DIR__ . '/../includes/class-icons.php';
if ( file_exists( __DIR__ . '/../includes/class-badge.php' ) ) { require_once __DIR__ . '/../includes/class-badge.php'; }
require_once __DIR__ . '/../includes/class-meta.php';

const CK = '_cashflow_courier_name';
const TK = '_cashflow_tracking_number';
const SK = '_cashflow_courier_status';

function order_with( array $meta ): WC_Order {
    CF_TestState::reset();
    $o = new WC_Order( 77, $meta );
    CF_TestState::$orders[77] = $o;
    return $o;
}
function three( WC_Order $o ): array { return [ $o->get_meta( CK ), $o->get_meta( TK ), $o->get_meta( SK ) ]; }
/** Draw the box, let $edit change what was posted, let $meanwhile change the order, press Update. */
function press_update( WC_Order $o, array $edit = [], ?callable $meanwhile = null ): void {
    $box   = new CashFlow_Meta();
    $_POST = array_merge( cf_form_values( cf_printed( fn() => $box->render_courier_meta_box( $o ) ) ), $edit );
    if ( $meanwhile ) { $meanwhile( $o ); }
    $box->save_courier_meta( 77 );
}

echo "── an untouched save changes nothing\n";
$words = [ '', 'unassigned', 'unbooked', 'booked', 'Pending', 'Booked', 'Picked up', 'In transit', 'Out for delivery',
           'Attempted', 'Held', 'Delivered', 'Returning', 'Returned', 'Cancelled', 'Lost', 'Failed', 'A new word' ];
$names = [ '', 'PostEx', 'Leopards', 'TCS', 'Trax', 'M&P', 'Pakistan Post', 'MNP', 'PakistanPost', 'some-new-courier' ];
$bad = [];
foreach ( $words as $w ) {
    foreach ( $names as $n ) {
        foreach ( [ '', 'TRK-1' ] as $t ) {
            $o = order_with( [ CK => $n, TK => $t, SK => $w ] );
            press_update( $o );
            if ( three( $o ) !== [ $n, $t, $w ] || $o->calls ) { $bad[] = "$n/$t/$w became " . implode( '/', three( $o ) ); }
        }
    }
}
ok( 'every status word with every courier name survives Update', ! $bad, count( $bad ) . ' changed, first: ' . ( $bad[0] ?? '' ) );
$o = order_with( [] );
press_update( $o );
ok( 'an order with no courier details gets none written', $o->all_meta() === [] );

echo "── what the person changed is saved\n";
$o = order_with( [] );
press_update( $o, [ CK => 'TCS' ] );
ok( 'assign a courier: unbooked', three( $o ) === [ 'TCS', '', 'unbooked' ], implode( '/', three( $o ) ) );
press_update( $o, [ TK => '  555 ' ] );
ok( 'then type its tracking number: booked', three( $o ) === [ 'TCS', '555', 'booked' ], implode( '/', three( $o ) ) );

$o = order_with( [ CK => 'PostEx', TK => 'A1', SK => 'In transit' ] );
press_update( $o, [ CK => 'M&P', TK => 'B2' ] );
ok( 'a new courier and number: booked with the new one', three( $o ) === [ 'M&P', 'B2', 'booked' ], implode( '/', three( $o ) ) );

$o = order_with( [ CK => 'PostEx', TK => 'A1', SK => 'Delivered' ] );
press_update( $o, [ TK => 'A2' ] );
ok( 'correcting the number keeps the status', three( $o ) === [ 'PostEx', 'A2', 'Delivered' ], implode( '/', three( $o ) ) );
press_update( $o, [ TK => '' ] );
ok( 'removing the number: unbooked', three( $o ) === [ 'PostEx', '', 'unbooked' ], implode( '/', three( $o ) ) );

$o = order_with( [ CK => 'Trax', TK => '', SK => 'unbooked' ] );
press_update( $o, [ CK => '' ] );
ok( 'taking the courier off: unassigned', three( $o ) === [ '', '', 'unassigned' ], implode( '/', three( $o ) ) );

echo "── CashFlow updated the order while the page was open\n";
$o = order_with( [ CK => 'PostEx', TK => '', SK => 'unbooked' ] );
press_update( $o, [], function ( $o ) {
    $o->update_meta_data( CK, 'TCS' ); $o->update_meta_data( TK, 'T9' ); $o->update_meta_data( SK, 'Delivered' );
} );
ok( 'an untouched save keeps what CashFlow wrote', three( $o ) === [ 'TCS', 'T9', 'Delivered' ], implode( '/', three( $o ) ) );

echo "── guards\n";
$o = order_with( [ CK => 'TCS', TK => 'T9', SK => 'Delivered' ] );
press_update( $o, [ CK => 'Trax', 'cashflow_meta_nonce' => 'wrong' ] );
ok( 'a bad nonce saves nothing', three( $o ) === [ 'TCS', 'T9', 'Delivered' ] );
$_POST = [ 'cashflow_meta_nonce' => 'nonce-cashflow_save_meta', CK => '', TK => '' ];
( new CashFlow_Meta() )->save_courier_meta( 77 );
ok( 'a page opened before this version, which cannot say what changed, saves nothing', three( $o ) === [ 'TCS', 'T9', 'Delivered' ] );
$html = cf_printed( fn() => ( new CashFlow_Meta() )->render_courier_meta_box( order_with( [ CK => '"><script>x', TK => '"><b>', SK => 'Booked' ] ) ) );
ok( 'saved values are escaped', ! str_contains( $html, '<script>x' ) && ! str_contains( $html, '"><b>' ) );

summary();
