<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Bar
 * Every notice this plugin shows in the WordPress admin is drawn here. It keeps
 * WordPress's own `notice` class, so WordPress puts it where notices belong.
 */
class CashFlow_Bar {

    private static $css_printed = false;

    /**
     * @param array $bar title, text; tone: brand|warning|danger; button: [ label, url, new_tab? ];
     *                   dismiss: the state to remember when this person closes it.
     */
    public static function show( array $bar ) {
        $tone = $bar['tone'] ?? 'brand';
        if ( ! self::$css_printed ) {
            self::$css_printed = true;
            echo '<style>' . self::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput
        }
        printf( '<div class="notice cf-bar cf-bar-%s">', esc_attr( $tone ) );
        echo '<span class="cf-bar-icon">' . ( 'brand' === $tone ? cf_logo( 20, false, '#7c3aed' ) : cf_icon( 'alert-triangle', 18 ) ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
        printf( '<div class="cf-bar-text"><strong>%s</strong><span>%s</span></div>', esc_html( $bar['title'] ), esc_html( $bar['text'] ) );
        if ( ! empty( $bar['button'] ) ) {
            list( $label, $url ) = $bar['button'];
            $new_tab = ! empty( $bar['button'][2] );
            printf(
                '<a class="cf-bar-go" href="%s"%s>%s%s</a>',
                esc_url( $url ),
                $new_tab ? ' target="_blank" rel="noopener"' : '',
                esc_html( $label ),
                $new_tab ? '<span class="screen-reader-text"> (opens in a new tab)</span>' : ''
            );
        }
        if ( ! empty( $bar['dismiss'] ) ) {
            printf(
                '<button type="button" class="cf-bar-x" aria-label="Dismiss" data-url="%s" data-state="%s" data-nonce="%s">%s</button>',
                esc_url( admin_url( 'admin-ajax.php' ) ),
                esc_attr( $bar['dismiss'] ),
                esc_attr( wp_create_nonce( 'cashflow_nonce' ) ),
                cf_icon( 'x', 16 ) // phpcs:ignore WordPress.Security.EscapeOutput
            );
            echo '<script>' . self::js() . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput
        }
        echo '</div>';
    }

    /** Hidden at once. If WordPress could not save that, the bar comes back and says so. */
    private static function js() {
        return "(function(){var x=document.currentScript.previousElementSibling,bar=x.parentNode;x.addEventListener('click',function(){"
            . "bar.style.display='none';"
            . "var d=new FormData();d.append('action','cashflow_dismiss_bar');d.append('nonce',x.dataset.nonce);d.append('state',x.dataset.state);"
            . "fetch(x.dataset.url,{method:'POST',body:d,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){if(!j||!j.success){throw 0;}})"
            . ".catch(function(){bar.style.display='';bar.querySelector('.cf-bar-text span').textContent='This could not be dismissed. Reload the page and try again.';});"
            . "});})();";
    }

    private static function css() {
        return '
.notice.cf-bar { display:flex; flex-wrap:wrap; align-items:center; gap:10px 12px; position:relative; box-sizing:border-box; margin:12px 20px 12px 0; padding:11px 12px; background:#fff; border:1px solid #dcdcde; border-radius:10px; box-shadow:0 1px 3px rgba(0,0,0,.06); color:#101517; font-size:13px; line-height:1.45; }
.wrap .notice.cf-bar { margin-right:0; }
.cf-bar-icon { flex:0 0 36px; height:36px; box-sizing:border-box; display:flex; align-items:center; justify-content:center; border:1px solid #ddd6fe; border-radius:9px; background:#f5f3ff; }
.cf-bar-warning .cf-bar-icon { color:#b45309; background:#fffbeb; border-color:#fde68a; }
.cf-bar-danger .cf-bar-icon { color:#b91c1c; background:#fef2f2; border-color:#fecaca; }
.cf-bar-text { flex:1 1 220px; min-width:0; }
.cf-bar-text strong { display:block; font-size:14px; font-weight:600; }
.cf-bar-text span { color:#50575e; overflow-wrap:anywhere; }
.cf-bar a.cf-bar-go { padding:7px 14px; border-radius:8px; background:#7c3aed; color:#fff; font-weight:600; text-decoration:none; white-space:nowrap; }
.cf-bar a.cf-bar-go:hover { background:#6d28d9; color:#fff; }
.cf-bar-x { display:flex; align-items:center; justify-content:center; width:32px; height:32px; padding:0; border:0; border-radius:7px; background:none; color:#646970; cursor:pointer; }
.cf-bar-x:hover { background:#f0f0f1; color:#101517; }
.cf-bar a.cf-bar-go:focus-visible, .cf-bar-x:focus-visible { outline:2px solid #7c3aed; outline-offset:2px; box-shadow:none; }
@media (max-width:600px) { .notice.cf-bar { margin-right:10px; } .cf-bar-x { position:absolute; top:5px; right:5px; } .cf-bar-text { padding-right:26px; } }
';
    }
}
