<?php
defined( 'ABSPATH' ) || exit;
$settings  = CashFlow_Plugin::get_settings();
$state     = CashFlow_Connection::state();
$connected = CashFlow_Connection::CONNECTED === $state;
$refused   = CashFlow_Connection::REFUSED === $state;
$site_url  = CashFlow_Security::get_verified_site_url();
$cf_pull   = $connected && class_exists( 'CashFlow_Sync_Pull' ) ? CashFlow_Sync_Pull::status_summary() : null;
$cf_cat    = $connected && class_exists( 'CashFlow_Catalog' ) ? CashFlow_Catalog::status_summary() : null;
?>
<div class="wrap cashflow-wrap">

  <!-- PageHeader (app style) -->
  <div class="cf-ph">
    <div class="cf-ph-left">
      <span class="cf-ph-icon"><?php echo cf_logo( 22 ); ?></span>
      <div>
        <div class="cf-ph-titlerow">
          <h1>CashFlow Sync</h1>
          <span class="cf-ver">v<?php echo esc_html( CASHFLOW_VERSION ); ?></span>
        </div>
        <p>Keeps your orders and products the same in WooCommerce and CashFlow</p>
      </div>
    </div>
    <div class="cf-ph-right">
      <?php echo CashFlow_Badge::html( $connected ? 'connected' : 'not_connected', $connected ? 'Connected' : 'Not connected' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
    </div>
  </div>
  <!-- WordPress puts admin notices after this line. Without it they land inside the title row. -->
  <hr class="wp-header-end">

  <?php if ( $connected ) : ?>
  <!-- ── CONNECTED STATE — tabbed ── -->

  <div class="cf-tabs" role="tablist" aria-label="CashFlow Sync">
    <button type="button" class="cf-tab is-active" id="cf-tab-store" data-tab="store" role="tab" aria-controls="cf-panel-store" aria-selected="true"><?php echo cf_icon( 'plug', 14 ); ?> Store</button>
    <button type="button" class="cf-tab" id="cf-tab-activity" data-tab="activity" role="tab" aria-controls="cf-panel-activity" aria-selected="false" tabindex="-1"><?php echo cf_icon( 'scroll-text', 14 ); ?> Activity</button>
    <button type="button" class="cf-tab" id="cf-tab-technical" data-tab="technical" role="tab" aria-controls="cf-panel-technical" aria-selected="false" tabindex="-1"><?php echo cf_icon( 'settings', 14 ); ?> Technical details</button>
  </div>

  <!-- Panel: Store -->
  <div class="cf-panel is-active" id="cf-panel-store" role="tabpanel" aria-labelledby="cf-tab-store">
    <div class="cf-card">
      <div class="cf-card-header">
        <h2><?php echo cf_icon( 'plug', 16 ); ?> Connected store</h2>
      </div>
      <div class="cf-card-body">
        <div class="cf-info-grid">
          <div class="cf-info-item">
            <span class="cf-info-label">Store address</span>
            <code><?php echo esc_html( $settings['store_url'] ); ?></code>
          </div>
          <div class="cf-info-item">
            <span class="cf-info-label">Connected on</span>
            <span><?php echo esc_html( CashFlow_Admin::store_time( get_gmt_from_date( $settings['connected_at'] ) ) ); ?></span>
          </div>
        </div>
        <div class="cf-actions">
          <button class="cf-btn cf-btn-danger" id="cf-disconnect-btn"><?php echo cf_icon( 'power', 15 ); ?> Disconnect</button>
        </div>
        <div id="cf-connect-msg" role="alert"></div>
      </div>
    </div>

    <?php if ( $cf_pull ) : $cf_health = CashFlow_Admin::orders_health( $cf_pull ); ?>
    <div class="cf-card">
      <div class="cf-card-header">
        <h2><?php echo cf_icon( 'refresh-cw', 16 ); ?> Orders</h2>
        <p>Order changes you make in CashFlow are copied to WooCommerce about once a minute</p>
      </div>
      <div class="cf-card-body">
        <p class="cf-health">
          <?php echo CashFlow_Badge::html( $cf_health['status'], $cf_health['word'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
          <span><?php echo esc_html( $cf_health['text'] ); ?></span>
        </p>
        <?php if ( '' !== $cf_pull['last_error'] ) : ?>
          <div class="cf-msg err"><p><strong>Last problem:</strong> <?php echo esc_html( $cf_pull['last_error'] ); ?></p></div>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ( $cf_cat ) : $cf_health = CashFlow_Admin::products_health( $cf_cat ); ?>
    <div class="cf-card">
      <div class="cf-card-header">
        <h2><?php echo cf_icon( 'arrow-up-right', 16 ); ?> Products</h2>
        <p>Product changes are sent to CashFlow about once a minute, and the full product list is checked once an hour</p>
      </div>
      <div class="cf-card-body">
        <p class="cf-health">
          <?php echo CashFlow_Badge::html( $cf_health['status'], $cf_health['word'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
          <span><?php echo esc_html( $cf_health['text'] ); ?></span>
        </p>
        <?php if ( ! $cf_cat['table_ready'] ) : ?>
          <div class="cf-msg err"><p>
            <strong>Product changes are not being sent to CashFlow.</strong> A table this plugin needs is missing from your
            website's database. Reload this page to create it. If this message stays, ask your web host to let
            WordPress create tables.
          </p></div>
        <?php endif; ?>
        <?php if ( ! $cf_cat['available'] ) : ?>
          <div class="cf-msg err"><p>
            <strong>Product changes are not being sent to CashFlow.</strong> A part of WooCommerce is missing. Check that WooCommerce is active and up to date.
          </p></div>
        <?php endif; ?>
        <?php if ( $cf_cat['not_connected'] ) : ?>
          <div class="cf-msg err"><p>
            <strong>Not connected:</strong> CashFlow did not accept this site's connection, so no product changes are being sent.
            Open the Integrations page in CashFlow and connect this store again.
          </p></div>
        <?php endif; ?>
        <?php if ( $cf_cat['site_refusal'] ) : ?>
          <div class="cf-msg err"><p>
            <strong>CashFlow did not accept this site's products:</strong> the addresses this site gives,
            <?php echo esc_html( (string) ( $cf_cat['site_refusal']['site']['siteurl'] ?? '' ) ); ?> and
            <?php echo esc_html( (string) ( $cf_cat['site_refusal']['site']['home'] ?? '' ) ); ?>,
            are not the store address CashFlow holds for this connection.
          </p></div>
        <?php endif; ?>
        <div class="cf-info-grid">
          <div class="cf-info-item">
            <span class="cf-info-label">Waiting to send</span>
            <span><?php echo (int) $cf_cat['pending']; ?></span>
          </div>
          <div class="cf-info-item">
            <span class="cf-info-label">Hourly check</span>
            <span><?php echo esc_html( $cf_cat['last_list_text'] ); ?></span>
          </div>
        </div>
        <?php if ( $cf_cat['parked'] > 0 ) : ?>
          <div class="cf-msg err"><p>
            <strong><?php echo (int) $cf_cat['parked']; ?> product(s) could not be sent after 5 tries</strong> and are set aside:
            product ID <?php echo esc_html( implode( ', ', array_map( 'intval', $cf_cat['parked_ids'] ) ) ); ?>.
            Open one of them and press Update to send it again. The hourly check also tries again.
          </p></div>
        <?php endif; ?>
        <?php if ( '' !== $cf_cat['last_error'] ) : ?>
          <div class="cf-msg err"><p>
            <strong>Last problem:</strong> <?php echo esc_html( $cf_cat['last_error'] ); ?>
          </p></div>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <!-- Panel: Activity -->
  <div class="cf-panel" id="cf-panel-activity" role="tabpanel" aria-labelledby="cf-tab-activity">
    <div class="cf-card">
      <div class="cf-card-header cf-card-header-row">
        <div>
          <h2><?php echo cf_icon( 'scroll-text', 16 ); ?> Activity</h2>
          <p>The last 50 things CashFlow Sync did</p>
        </div>
        <button type="button" class="cf-btn cf-btn-ghost" id="cf-load-log-btn"><?php echo cf_icon( 'refresh-cw', 15 ); ?> Refresh</button>
      </div>
      <div class="cf-card-body">
        <div id="cf-log-container"></div>
      </div>
    </div>
  </div>

  <!-- Panel: Technical details -->
  <div class="cf-panel" id="cf-panel-technical" role="tabpanel" aria-labelledby="cf-tab-technical">
    <div class="cf-card">
      <div class="cf-card-header">
        <h2><?php echo cf_icon( 'settings', 16 ); ?> Technical details</h2>
        <p>You do not need these day to day. CashFlow support may ask for them.</p>
      </div>
      <div class="cf-card-body">
        <div class="cf-info-grid">
          <?php
          $cf_facts = [ 'Store ID' => $settings['store_id'] ];
          if ( $cf_pull ) {
            $cf_facts['Order check scheduled'] = $cf_pull['scheduled'] ? 'Yes' : 'No';
            $cf_facts['Last order check']      = CashFlow_Admin::store_time( $cf_pull['last_poll_at'] );
            $cf_facts['Last order result']     = $cf_pull['last_ack_outcome'] ?: 'None yet';
            $cf_facts['Order changes saved']   = (int) $cf_pull['applied_count'];
          }
          if ( $cf_cat ) {
            $cf_facts['Products last sent']         = CashFlow_Admin::store_time( $cf_cat['last_send_at'] );
            $cf_facts['Products sent']              = (int) $cf_cat['sent_count'];
            $cf_facts['Warnings in the last send']  = (int) $cf_cat['last_warnings'];
            if ( $cf_cat['site_refusal'] ) {
              $cf_facts['Why products were not accepted'] = (string) ( $cf_cat['site_refusal']['reason'] ?? '' );
            }
          }
          foreach ( $cf_facts as $cf_label => $cf_value ) :
          ?>
          <div class="cf-info-item">
            <span class="cf-info-label"><?php echo esc_html( $cf_label ); ?></span>
            <span><?php echo esc_html( (string) $cf_value ); ?></span>
          </div>
          <?php endforeach; ?>
        </div>
        <h3>Addresses CashFlow uses on this site</h3>
        <?php
        $base = $site_url . '/wp-json/cashflow/v1';
        $eps  = [
          ['POST', '/order-status', 'Change an order status'],
          ['POST', '/update-stock', 'Change product stock'],
          ['GET',  '/ping',         'Check the site answers'],
          ['GET',  '/status',       'Check the plugin and connection'],
        ];
        foreach ( $eps as [$m, $p, $d] ) :
        ?>
        <div class="cf-ep">
          <span class="cf-ep-method cf-ep-<?php echo esc_attr( strtolower( $m ) ); ?>"><?php echo esc_html( $m ); ?></span>
          <code><?php echo esc_html( $base . $p ); ?></code>
          <span class="cf-ep-desc"><?php echo esc_html( $d ); ?></span>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <?php else : ?>
  <!-- ── DISCONNECTED STATE — passive guidance ── -->

  <div class="cf-card">
    <div class="cf-card-header">
      <h2><?php echo cf_icon( 'plug', 16 ); ?> Not connected</h2>
      <p><?php echo $refused ? 'CashFlow no longer knows this shop' : "This site isn't linked to a CashFlow store yet"; ?></p>
    </div>
    <div class="cf-card-body">

      <?php if ( $refused ) : ?>
      <div class="cf-msg err"><p>
        This shop was connected, but CashFlow does not accept that connection any more. Orders and products
        are not being shared. Connect it again to carry on.
      </p></div>
      <?php endif; ?>

      <p class="cf-guidance-text">
        You connect this site from the CashFlow app. Open the Integrations page in CashFlow
        and connect your WooCommerce store there. This page then shows Connected by itself,
        with nothing to copy or paste.
      </p>

      <a href="<?php echo esc_url( CashFlow_Connection::connect_url() ); ?>" target="_blank" rel="noopener" class="cf-btn cf-btn-primary">
        <?php echo cf_icon( 'arrow-up-right', 15 ); ?> Open CashFlow Integrations
      </a>

      <div class="cf-detected-site">
        <span class="cf-detected-label"><?php echo cf_icon( 'globe', 13 ); ?> Your store address</span>
        <code><?php echo esc_html( $site_url ); ?></code>
        <span class="cf-detected-note">Use this same address when you connect in CashFlow</span>
      </div>

    </div>
  </div>

  <?php endif; ?>

</div><!-- .cashflow-wrap -->
