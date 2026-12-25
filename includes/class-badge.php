<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Badge
 * The one list of what colour a status has, and the one badge that shows it.
 * Order, courier, payment and connection statuses all read it, and it follows
 * the app (cashflow-frontend components/shared/badges.jsx and tones.js).
 */
class CashFlow_Badge {

    // base: tints and borders. text: words on a light page.
    const TONES = [
        'success' => [ 'base' => '#22c55e', 'text' => '#15803d' ],
        'info'    => [ 'base' => '#3b82f6', 'text' => '#1d4ed8' ],
        'warning' => [ 'base' => '#f59e0b', 'text' => '#b45309' ],
        'danger'  => [ 'base' => '#ef4444', 'text' => '#b91c1c' ],
        'neutral' => [ 'base' => '#6b7280', 'text' => '#4b5563' ],
        'brand'   => [ 'base' => '#7c3aed', 'text' => '#6d28d9' ],
    ];

    // status => [ tone, icon ]
    const STATUSES = [
        'completed'        => [ 'success', 'check-circle' ],
        'delivered'        => [ 'success', 'check-circle' ],
        'paid'             => [ 'success', 'check-circle' ],
        'connected'        => [ 'success', 'check-circle' ],
        'booked'           => [ 'info',    'package-plus' ],
        'processing'       => [ 'info',    'package-plus' ],
        'picked_up'        => [ 'info',    'package-plus' ],
        'shipped'          => [ 'info',    'truck' ],
        'in_transit'       => [ 'info',    'truck' ],
        'out_for_delivery' => [ 'info',    'truck' ],
        'returned'         => [ 'warning', 'rotate-cw' ],
        'returning'        => [ 'warning', 'rotate-cw' ],
        'on_hold'          => [ 'warning', 'rotate-cw' ],
        'held'             => [ 'warning', 'rotate-cw' ],
        'partial'          => [ 'warning', 'rotate-cw' ],
        'failed'           => [ 'danger',  'alert-triangle' ],
        'attempted'        => [ 'danger',  'alert-triangle' ],
        'lost'             => [ 'danger',  'alert-triangle' ],
        'unpaid'           => [ 'danger',  'alert-triangle' ],
        'refunded'         => [ 'brand',   'banknote' ],
        'pending'          => [ 'neutral', 'clock' ],
        'unbooked'         => [ 'neutral', 'clock' ],
        'cancelled'        => [ 'neutral', 'clock' ],
        'unassigned'       => [ 'neutral', 'circle' ],
        'checkout_draft'   => [ 'neutral', 'circle' ],
        'not_connected'    => [ 'neutral', 'circle' ],
    ];

    public function __construct() {
        add_action( 'admin_head', [ __CLASS__, 'print_css' ] );
    }

    /** 'On hold', 'on-hold' and 'on_hold' are one status. */
    public static function key( $status ) {
        return preg_replace( '/[\s-]+/', '_', strtolower( trim( (string) $status ) ) );
    }

    public static function tone( $status ) {
        return self::STATUSES[ self::key( $status ) ][0] ?? 'neutral';
    }

    public static function text_color( $status ) {
        return self::TONES[ self::tone( $status ) ]['text'];
    }

    public static function background( $status ) {
        return self::tint( self::TONES[ self::tone( $status ) ]['base'], 0.10 );
    }

    public static function border( $status ) {
        return self::tint( self::TONES[ self::tone( $status ) ]['base'], 0.25 );
    }

    /** Mixed with white rather than see-through, so a grey table row cannot darken it. */
    private static function tint( $hex, $share ) {
        $out = '#';
        foreach ( str_split( substr( $hex, 1 ), 2 ) as $part ) {
            $out .= sprintf( '%02x', (int) round( 255 - ( 255 - hexdec( $part ) ) * $share ) );
        }
        return $out;
    }

    /**
     * The badge, escaped and ready to echo. Do not pass it through
     * wp_kses_post(): that removes the icon.
     *
     * @param string $status Picks the colour and the icon.
     * @param string $label  The word shown.
     * @param array  $args   title: a line above the word. tip: plain text lines for
     *                       the tooltip. copy: text a click copies (makes it a button).
     */
    public static function html( $status, $label, $args = [] ) {
        $icon  = self::STATUSES[ self::key( $status ) ][1] ?? 'circle';
        $class = 'cf-badge cf-badge-' . self::tone( $status );
        $attrs = '';

        if ( ! empty( $args['tip'] ) ) {
            // WooCommerce puts data-tip into the page as HTML, so each line is escaped first.
            $class .= ' tips';
            $attrs .= sprintf( ' data-tip="%s"', esc_attr( implode( '<br>', array_map( 'esc_html', (array) $args['tip'] ) ) ) );
        }

        $words = ! empty( $args['title'] ) ? '<strong>' . esc_html( $args['title'] ) . '</strong>' : '';
        $words = '<span class="cf-badge-text">' . $words . '<span>' . esc_html( $label ) . '</span></span>';

        if ( ! empty( $args['copy'] ) ) {
            return sprintf(
                '<button type="button" class="%s cf-badge-copy" data-copy="%s"%s>%s%s<span class="screen-reader-text">Copy these details</span></button>',
                esc_attr( $class ), esc_attr( $args['copy'] ), $attrs, cf_icon( $icon, 14 ), $words
            );
        }
        return sprintf( '<span class="%s"%s>%s%s</span>', esc_attr( $class ), $attrs, cf_icon( $icon, 14 ), $words );
    }

    /** The order screens (new and old order storage) and this plugin's own page. */
    public static function on_our_screens() {
        $page   = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
        $screen = get_current_screen();
        return in_array( $page, [ 'wc-orders', 'cashflow-sync' ], true )
            || ( $screen && 'shop_order' === $screen->post_type );
    }

    public static function css() {
        $css = '
.cf-badge { display:inline-flex; align-items:center; gap:5px; max-width:100%; padding:4px 9px; border:1px solid; border-radius:14px; font-family:inherit; font-size:12px; font-weight:600; line-height:1.3; text-align:left; }
.cf-badge .cf-ic { flex-shrink:0; }
.cf-badge-text > strong, .cf-badge-text > span { display:block; font-weight:600; }
.cf-badge-copy { cursor:pointer; }
.cf-badge-copy:hover { filter:brightness(.97); }
.cf-badge-copy:focus-visible { outline:2px solid #7c3aed; outline-offset:2px; }
';
        foreach ( self::TONES as $name => $tone ) {
            $css .= sprintf(
                ".cf-badge-%s { color:%s; background:%s; border-color:%s; }\n",
                $name, $tone['text'], self::tint( $tone['base'], 0.10 ), self::tint( $tone['base'], 0.25 )
            );
        }
        return $css;
    }

    public static function print_css() {
        if ( ! self::on_our_screens() ) return;
        echo '<style id="cf-badge-css">' . self::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput
    }
}
