<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Meta
 * HPOS-only. Uses WC order API exclusively.
 */
class CashFlow_Meta {

    // Every courier status word CashFlow sends, with the spellings stored for it.
    // Its colour comes from CashFlow_Badge.
    private static $statuses = [
        'unassigned'       => [ 'label' => 'Unassigned',       'raw' => [ 'unassigned', 'Unassigned' ] ],
        'unbooked'         => [ 'label' => 'Unbooked',         'raw' => [ 'unbooked', 'Unbooked' ] ],
        'pending'          => [ 'label' => 'Pending',          'raw' => [ 'pending', 'Pending' ] ],
        'booked'           => [ 'label' => 'Booked',           'raw' => [ 'booked', 'Booked' ] ],
        'picked_up'        => [ 'label' => 'Picked Up',        'raw' => [ 'picked_up', 'Picked up', 'Picked Up' ] ],
        'in_transit'       => [ 'label' => 'In Transit',       'raw' => [ 'in_transit', 'In transit', 'In Transit' ] ],
        'out_for_delivery' => [ 'label' => 'Out for Delivery', 'raw' => [ 'out_for_delivery', 'Out for delivery', 'Out for Delivery' ] ],
        'attempted'        => [ 'label' => 'Attempted',        'raw' => [ 'attempted', 'Attempted' ] ],
        'held'             => [ 'label' => 'Held',             'raw' => [ 'held', 'Held' ] ],
        'delivered'        => [ 'label' => 'Delivered',        'raw' => [ 'delivered', 'Delivered' ] ],
        'returning'        => [ 'label' => 'Returning',        'raw' => [ 'returning', 'Returning' ] ],
        'returned'         => [ 'label' => 'Returned',         'raw' => [ 'returned', 'Returned' ] ],
        'cancelled'        => [ 'label' => 'Cancelled',        'raw' => [ 'cancelled', 'Cancelled' ] ],
        'lost'             => [ 'label' => 'Lost',             'raw' => [ 'lost', 'Lost' ] ],
    ];

    // The names CashFlow itself sends (cashflow-backend couriers/displayName.js).
    // They are the option values, so a courier CashFlow saved is always found.
    private static $couriers = [
        'PostEx'        => 'PostEx',
        'Leopards'      => 'Leopards Courier',
        'TCS'           => 'TCS Courier',
        'Trax'          => 'Trax',
        'M&P'           => 'M&P',
        'Pakistan Post' => 'Pakistan Post',
    ];

    // What this box itself saved for two of them before it used those names.
    private static $old_courier_names = [
        'MNP'          => 'M&P',
        'PakistanPost' => 'Pakistan Post',
    ];


    // ── Helpers: pull from single map ────────────────────────────────

    private static function status_label( $key ) {
        $key = self::normalize_status_key( $key );
        return self::$statuses[ $key ]['label'] ?? ucfirst( str_replace( '_', ' ', $key ) );
    }

    private static function status_raw_values( $key ) {
        return self::$statuses[ $key ]['raw'] ?? [ $key ];
    }

    private static function normalize_status_key( $raw ) {
        return CashFlow_Badge::key( $raw ) ?: 'unassigned';
    }

    private static function badge( $raw, $args = [] ) {
        return CashFlow_Badge::html( self::normalize_status_key( $raw ), self::status_label( $raw ), $args );
    }

    private static function courier_name( $raw ) {
        $raw = trim( (string) $raw );
        return self::$old_courier_names[ $raw ] ?? $raw;
    }

    private static function courier_label( $raw ) {
        $name = self::courier_name( $raw );
        return self::$couriers[ $name ] ?? $name;
    }

    public function __construct() {
        add_action( 'add_meta_boxes',                                      [ $this, 'add_courier_meta_box'     ]       );
        add_action( 'woocommerce_process_shop_order_meta',                 [ $this, 'save_courier_meta'        ], 10, 1 );
        add_action( 'woocommerce_admin_order_data_after_shipping_address', [ $this, 'display_courier_meta_box' ], 10, 1 );

        add_filter( 'woocommerce_shop_order_list_table_columns',       [ $this, 'add_tracking_column'         ], 20    );
        add_action( 'woocommerce_shop_order_list_table_custom_column', [ $this, 'render_tracking_column_hpos' ], 10, 2 );

        add_action( 'woocommerce_order_list_table_restrict_manage_orders', [ $this, 'render_courier_filter' ]       );
        add_filter( 'woocommerce_order_query_args',                        [ $this, 'apply_courier_filter'  ]       );

        add_action( 'admin_footer', [ $this, 'admin_scripts' ] );
    }


    // ════════════════════════════════════════════════════════════════
    // META BOX
    // ════════════════════════════════════════════════════════════════

    public function add_courier_meta_box() {
        $screen = class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
            && wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
            ? wc_get_page_screen_id( 'shop-order' )
            : 'shop_order';

        add_meta_box(
            'cashflow_courier_meta',
            'CashFlow courier',
            [ $this, 'render_courier_meta_box' ],
            $screen,
            'side',
            'high'
        );
    }

    public function render_courier_meta_box( $post_or_order ) {
        $order = $this->get_order( $post_or_order );
        if ( ! $order ) return;

        $courier_name    = self::courier_name( $order->get_meta( '_cashflow_courier_name' ) );
        $tracking_number = $order->get_meta( '_cashflow_tracking_number' );
        $courier_status  = $order->get_meta( '_cashflow_courier_status' );

        $options = [ '' => 'No courier' ] + self::$couriers;
        if ( ! isset( $options[ $courier_name ] ) ) {
            // A courier this version does not know stays selectable, or Update would blank it.
            $options[ $courier_name ] = $courier_name;
        }

        wp_nonce_field( 'cashflow_save_meta', 'cashflow_meta_nonce' );
        ?>
        <div class="cashflow-meta-box">
            <input type="hidden" name="_cashflow_courier_name_shown" value="<?php echo esc_attr( $courier_name ); ?>">
            <input type="hidden" name="_cashflow_tracking_number_shown" value="<?php echo esc_attr( $tracking_number ); ?>">
            <p>
                <label for="cf-courier-name"><strong>Courier</strong></label><br>
                <select id="cf-courier-name" name="_cashflow_courier_name" style="width:100%;margin-top:4px">
                    <?php foreach ( $options as $val => $label ) {
                        printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $courier_name, $val, false ), esc_html( $label ) );
                    } ?>
                </select>
            </p>
            <p>
                <label for="cf-tracking-number"><strong>Tracking number</strong></label><br>
                <input type="text" id="cf-tracking-number" name="_cashflow_tracking_number"
                       value="<?php echo esc_attr( $tracking_number ); ?>"
                       placeholder="e.g. 29130090000774"
                       style="width:100%;margin-top:4px">
                <?php if ( $tracking_number ) : ?>
                <button type="button" class="button-link cf-copy" data-copy="<?php echo esc_attr( $tracking_number ); ?>">Copy tracking number</button>
                <?php endif; ?>
            </p>
            <?php if ( $courier_status ) : ?>
            <p>Status: <?php echo self::badge( $courier_status ); // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
            <?php endif; ?>
        </div>
        <?php
    }


    // ════════════════════════════════════════════════════════════════
    // SAVE
    // ════════════════════════════════════════════════════════════════

    private static function posted( $key ) {
        return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
    }

    /**
     * Saves only what the person changed in the box. CashFlow writes these same
     * three fields, so an untouched box must leave them alone: rewriting them on
     * every Update turned Delivered orders back to Booked.
     */
    public function save_courier_meta( $order_id ) {
        if ( ! isset( $_POST['cashflow_meta_nonce'] ) ) return;
        if ( ! wp_verify_nonce( $_POST['cashflow_meta_nonce'], 'cashflow_save_meta' ) ) return;

        // The box also posts what it showed. Without that there is no telling an
        // edit from a value CashFlow changed while the page was open.
        if ( ! isset( $_POST['_cashflow_courier_name_shown'], $_POST['_cashflow_tracking_number_shown'] ) ) return;

        $courier         = self::posted( '_cashflow_courier_name' );
        $tracking        = self::posted( '_cashflow_tracking_number' );
        $courier_edited  = $courier !== self::posted( '_cashflow_courier_name_shown' );
        $tracking_edited = $tracking !== self::posted( '_cashflow_tracking_number_shown' );
        if ( ! $courier_edited && ! $tracking_edited ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        $old_courier  = self::courier_name( $order->get_meta( '_cashflow_courier_name' ) );
        $old_tracking = trim( (string) $order->get_meta( '_cashflow_tracking_number' ) );
        if ( ! $courier_edited )  $courier  = $old_courier;
        if ( ! $tracking_edited ) $tracking = $old_tracking;

        if ( $courier_edited )  $order->update_meta_data( '_cashflow_courier_name',    $courier  );
        if ( $tracking_edited ) $order->update_meta_data( '_cashflow_tracking_number', $tracking );

        // A different courier, or a tracking number added or removed, is a new
        // booking state. Correcting a number is not, so its status stays.
        if ( $courier !== $old_courier || ( '' === $tracking ) !== ( '' === $old_tracking ) ) {
            $order->update_meta_data( '_cashflow_courier_status', self::booking_state( $courier, $tracking ) );
        }
        $order->save();
    }

    /** The status of an order nobody has reported a courier status for. */
    private static function booking_state( $courier, $tracking ) {
        if ( '' === $courier ) return 'unassigned';
        return '' === $tracking ? 'unbooked' : 'booked';
    }


    // ════════════════════════════════════════════════════════════════
    // INLINE DISPLAY — after shipping address
    // ════════════════════════════════════════════════════════════════

    public function display_courier_meta_box( $order ) {
        $order = $this->get_order( $order );
        if ( ! $order ) return;

        $tracking = $order->get_meta( '_cashflow_tracking_number' );
        $courier  = $order->get_meta( '_cashflow_courier_name' );
        $status   = $order->get_meta( '_cashflow_courier_status' );

        if ( ! $tracking ) return;
        ?>
        <div style="margin-top:12px;padding:10px 12px;background:#f5f3ff;border-radius:8px;border:1px solid #ddd6fe">
            <p style="margin:0 0 4px;font-weight:600;color:#7c3aed;font-size:12px;">CashFlow shipment</p>
            <?php if ( $courier ) : ?>
            <p style="margin:2px 0;font-size:13px"><strong>Courier:</strong> <?php echo esc_html( self::courier_label( $courier ) ); ?></p>
            <?php endif; ?>
            <p style="margin:2px 0;font-size:13px"><strong>Tracking:</strong>
                <code style="background:#ede9fe;padding:2px 6px;border-radius:4px"><?php echo esc_html( $tracking ); ?></code>
            </p>
            <?php if ( $status ) : ?>
            <p style="margin:2px 0;font-size:13px"><strong>Status:</strong> <?php echo self::badge( $status ); // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
            <?php endif; ?>
        </div>
        <?php
    }


    // ════════════════════════════════════════════════════════════════
    // COLUMN
    // ════════════════════════════════════════════════════════════════

    public function add_tracking_column( $columns ) {
        $new = [];
        foreach ( $columns as $key => $col ) {
            $new[ $key ] = $col;
            if ( $key === 'order_status' ) {
                $new['cashflow_courier'] = 'Courier status';
            }
        }
        return $new;
    }

    public function render_tracking_column_hpos( $column, $order ) {
        if ( $column !== 'cashflow_courier' ) return;
        $this->render_courier_column_output( $order );
    }

    private function render_courier_column_output( $order ) {
        if ( ! $order ) return;

        $courier  = trim( (string) $order->get_meta( '_cashflow_courier_name' ) );
        $tracking = trim( (string) $order->get_meta( '_cashflow_tracking_number' ) );
        $raw      = trim( (string) $order->get_meta( '_cashflow_courier_status' ) );

        // Derive if empty
        if ( empty( $raw ) ) {
            $raw = self::booking_state( $courier, $tracking );
        }

        $details = [
            'Courier: '  . ( '' !== $courier  ? self::courier_label( $courier ) : 'Unassigned' ),
            'Tracking: ' . ( '' !== $tracking ? $tracking : 'None' ),
            'Status: '   . self::status_label( $raw ),
        ];

        // phpcs:ignore WordPress.Security.EscapeOutput
        echo self::badge( $raw, [
            'title' => self::courier_label( $courier ),
            'tip'   => array_merge( $details, [ 'Click to copy' ] ),
            'copy'  => implode( "\n", array_merge( [ 'Order: ' . $order->get_order_number() ], $details ) ),
        ] );
    }


    // ════════════════════════════════════════════════════════════════
    // FILTER
    // ════════════════════════════════════════════════════════════════

    public function render_courier_filter() {
        $selected = isset( $_GET['cf_courier_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['cf_courier_filter'] ) ) : '';
        $groups   = [
            'Courier status'  => array_map( fn( $s ) => $s['label'], self::$statuses ),
            'Courier company' => self::$couriers,
        ];

        echo '<select name="cf_courier_filter" aria-label="Filter by courier" style="margin-left:8px;">';
        echo '<option value="">All couriers</option>';
        foreach ( $groups as $group => $options ) {
            printf( '<optgroup label="%s">', esc_attr( $group ) );
            foreach ( $options as $val => $label ) {
                printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $selected, $val, false ), esc_html( $label ) );
            }
            echo '</optgroup>';
        }
        echo '</select>';
    }

    public function apply_courier_filter( $args ) {
        if ( empty( $_GET['cf_courier_filter'] ) ) return $args;

        $filter = sanitize_text_field( wp_unslash( $_GET['cf_courier_filter'] ) );

        if ( isset( self::$statuses[ $filter ] ) ) {
            $has_status = [
                'key'     => '_cashflow_courier_status',
                'value'   => self::status_raw_values( $filter ),
                'compare' => 'IN',
            ];
            // The column also says Unassigned for an order that never had a courier,
            // and nothing writes a status on those.
            $args['meta_query'][] = 'unassigned' !== $filter ? $has_status : [
                'relation' => 'OR',
                $has_status,
                [
                    'relation' => 'AND',
                    [ 'key' => '_cashflow_courier_status', 'compare' => 'NOT EXISTS' ],
                    [ 'key' => '_cashflow_courier_name',   'compare' => 'NOT EXISTS' ],
                ],
            ];
        } else {
            $args['meta_query'][] = [
                'key'     => '_cashflow_courier_name',
                'value'   => array_merge( [ $filter ], array_keys( self::$old_courier_names, $filter, true ) ),
                'compare' => 'IN',
            ];
        }

        return $args;
    }


    // ════════════════════════════════════════════════════════════════
    // SCRIPTS
    // ════════════════════════════════════════════════════════════════

    public function admin_scripts() {
        if ( ! CashFlow_Badge::on_our_screens() ) return;
        ?>
        <script>
        jQuery(function($){
            $(document).on( 'click', '.cf-badge-copy, .cf-copy', function(e) {
                e.preventDefault();
                e.stopPropagation();
                var $words = $(this).find('.cf-badge-text');
                if ( ! $words.length ) $words = $(this);
                if ( $words.data('cfWas') ) return;
                function say( text ) {
                    $words.data( 'cfWas', $words.html() ).text( text );
                    if ( window.wp && wp.a11y ) wp.a11y.speak( text );
                    setTimeout(function(){ $words.html( $words.data('cfWas') ).removeData('cfWas'); }, 1200 );
                }
                // Browsers offer the clipboard on https pages only.
                if ( ! navigator.clipboard ) { say( 'Could not copy' ); return; }
                navigator.clipboard.writeText( $(this).attr('data-copy') ).then(
                    function(){ say( 'Copied' ); },
                    function(){ say( 'Could not copy' ); }
                );
            });
        });
        </script>
        <?php
    }


    // ════════════════════════════════════════════════════════════════
    // HELPER
    // ════════════════════════════════════════════════════════════════

    private function get_order( $post_or_order ) {
        if ( $post_or_order instanceof WC_Order ) return $post_or_order;
        $id = is_object( $post_or_order ) ? $post_or_order->ID : (int) $post_or_order;
        return wc_get_order( $id );
    }
}