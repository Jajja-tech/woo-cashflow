/* CashFlow Sync: the plugin's own page. */
(function($) {
    'use strict';

    const { ajaxUrl, nonce } = cashflowAdmin;

    // ── Inline Lucide icons (mirror includes/class-icons.php) ──────
    const svg = (paths, size) =>
        '<svg class="cf-ic" width="' + (size||14) + '" height="' + (size||14) + '" viewBox="0 0 24 24" ' +
        'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" ' +
        'stroke-linejoin="round" aria-hidden="true">' + paths + '</svg>';
    const IC = {
        check: svg('<path d="M20 6 9 17l-5-5"/>'),
        x:     svg('<path d="M18 6 6 18"/><path d="m6 6 12 12"/>'),
        err:   svg('<circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/>'),
    };
    // Brand loader — SVG port of the app's CascadeLoader (mirrors cf_logo() in
    // includes/class-icons.php). One loader language across app + plugin.
    function brandMark(size, loading) {
        const rect = (cx, cy, w, h, d) =>
            `<g transform="rotate(-45 ${cx} ${cy})"><rect class="cf-ink" style="animation-delay:${d}" x="${cx - w/2}" y="${cy - h/2}" width="${w}" height="${h}" rx="17"/></g>`;
        const arrow =
            `<g transform="translate(31.3 221.6) rotate(-45) translate(0 -33)"><g class="cf-ink" style="animation-delay:.26s">` +
            `<rect x="0" y="16" width="241" height="34" rx="17"/><polygon points="226,0 226,66 270,33"/></g></g>`;
        return `<svg class="cf-mark${loading ? ' is-loading' : ''}" width="${size}" height="${size}" viewBox="0 0 250 250" fill="var(--cf)" style="vertical-align:-3px" aria-hidden="true">` +
            rect(51,55,40,34,'0s') + rect(88,93,143,34,'.13s') + arrow + rect(161,165,143,34,'.39s') + rect(197,202,40,34,'.52s') +
            `</svg>`;
    }
    const spin = brandMark(15, true);

    // ── Helpers ────────────────────────────────────────────────────
    function msg(el, html, type) {
        $(el).attr('class', 'cf-msg ' + type).html(html);
    }

    function setBtn(btn, loading, text) {
        if (loading) {
            $(btn).data('orig', $(btn).html())
                  .html(spin + ' ' + text)
                  .prop('disabled', true);
        } else {
            $(btn).html($(btn).data('orig') || $(btn).html())
                  .prop('disabled', false);
        }
    }

    function ajax(action, data, onOk, onErr) {
        return $.post(ajaxUrl, { action, nonce, ...data })
            .done(r => r.success ? onOk(r.data) : onErr && onErr(r.data?.message || 'Error'))
            .fail(() => onErr && onErr('no answer from this website'));
    }

    function esc(s) {
        return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }

    // ── Tabs ───────────────────────────────────────────────────────
    let logLoaded = false;
    function openTab(tab) {
        $('.cf-tab').removeClass('is-active').attr({ 'aria-selected': 'false', tabindex: '-1' });
        $(tab).addClass('is-active').attr('aria-selected', 'true').removeAttr('tabindex');
        $('.cf-panel').removeClass('is-active');
        $('#' + $(tab).attr('aria-controls')).addClass('is-active');
        if ($(tab).data('tab') === 'activity' && !logLoaded) loadLog();
    }
    $('.cf-tab').on('click', function() { openTab(this); }).on('keydown', function(e) {
        const step = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
        if (!step) return;
        e.preventDefault();
        const $tabs = $('.cf-tab');
        const next = $tabs.get(($tabs.index(this) + step + $tabs.length) % $tabs.length);
        next.focus();
        openTab(next);
    });

    // ── Disconnect ─────────────────────────────────────────────────
    $('#cf-disconnect-btn').on('click', function() {
        if (!confirm('Disconnect this site from CashFlow? Order and product updates stop until you connect it again from the Integrations page in CashFlow.')) return;
        setBtn(this, true, 'Disconnecting…');
        ajax('cashflow_disconnect', {},
            () => location.reload(),
            (e) => { msg('#cf-connect-msg', IC.err + ` ${esc(e)}`, 'err'); setBtn(this, false); }
        );
    });

    // ── Activity ───────────────────────────────────────────────────
    function loadLog() {
        const btn = document.getElementById('cf-load-log-btn');
        setBtn(btn, true, 'Loading…');
        ajax('cashflow_get_sync_log', {},
            (d) => {
                logLoaded = true;
                setBtn(btn, false);
                const logs = d.logs || [];
                if (!logs.length) {
                    $('#cf-log-container').removeAttr('class').html('<p class="cf-log-empty">Nothing has happened yet.</p>');
                    return;
                }
                const rows = logs.map(l =>
                    `<tr><td class="cf-log-time">${esc(l.time)}</td><td>${esc(l.event)}</td><td class="cf-log-time">${esc(l.item)}</td>` +
                    `<td><span class="cf-badge cf-badge-${l.ok ? 'success' : 'danger'}">${l.ok ? IC.check : IC.x} ${l.ok ? 'Done' : 'Problem'}</span></td>` +
                    `<td>${esc(l.message)}</td></tr>`).join('');
                $('#cf-log-container').removeAttr('class').html('<div class="cf-table-wrap" tabindex="0" role="region" aria-label="Activity"><table class="cf-log-table"><thead><tr>' +
                    '<th>When</th><th>What happened</th><th>For</th><th>Result</th><th>Details</th></tr></thead><tbody>' + rows + '</tbody></table></div>');
            },
            (e) => {
                setBtn(btn, false);
                msg('#cf-log-container', IC.err + ` <p>The activity list did not load: ${esc(e)}. Press Refresh to try again.</p>`, 'err');
            }
        );
    }
    $('#cf-load-log-btn').on('click', loadLog);

})(jQuery);
