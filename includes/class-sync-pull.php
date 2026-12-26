<?php
defined( 'ABSPATH' ) || exit;

/**
 * CashFlow_Sync_Pull
 *
 * Asks CashFlow once a minute what this store has to do, does it, and answers
 * with the result: orders that changed in CashFlow (CashFlow_Order_State),
 * orders made there (create), courier details, and which orders CashFlow wants
 * to be sent.
 *
 * WHY THE STORE ASKS: a request from CashFlow's server to wp-json is now and
 * then answered by the host's bot protection instead of WordPress (SiteGround
 * Anti-Bot, Cloudflare). A request from this site to CashFlow has no such wall.
 *
 * An answer that gets lost needs nothing here: CashFlow hands the same work out
 * again, and both kinds of work can be repeated safely.
 *
 * Scheduling uses Action Scheduler (bundled with WooCommerce, which this
 * plugin hard-requires): its claim-locking means two overlapping runners
 * cannot double-pull, which raw wp_schedule_event cannot guarantee.
 */
class CashFlow_Sync_Pull {

    const TICK_HOOK     = 'cashflow_sync_pull_tick';
    const AS_GROUP      = 'cashflow';
    const STATS_OPTION  = 'cashflow_sync_pull_stats';
    const POLL_LIMIT    = 3;

    /**
     * What this plugin can DO, declared on every poll. The backend hands out a
     * command only for a capability declared in that same poll — never by
     * comparing version numbers — so a store on an older plugin simply never
     * receives work it cannot run, and nothing waits on it by accident.
     * Add a capability here only when the code that runs it ships with it.
     */
    // catalog.push@1: this plugin pushes its own products to CashFlow's catalogue routes
    // (CashFlow_Catalog). Declared here because the poll is where CashFlow
    // learns what a store can do; the frontend shows "Resend catalogue" only
    // for a store that has declared it. It is NOT a command capability —
    // run_command still refuses anything but order.create.
    // courier.meta@1: the poll reply may carry courier details, which
    // CashFlow_Courier_Details saves.
    // order.payment@1: those details may carry the advance and the amount to collect.
    // order.push@1 and shipping.report@1: CashFlow_Orders brings the orders and
    // delivery methods that CashFlow asks for in the poll's answer.
    // order.state@1: the poll's answer may carry order_states, which
    // CashFlow_Order_State puts on the orders.
    const SUPPORTS = [ 'order.create@1', 'order.state@1', 'catalog.push@1', 'courier.meta@1', 'order.payment@1', 'order.push@1', 'shipping.report@1' ];
    const INTERVAL      = 60; // seconds

    public function __construct() {
        // Register on init: Action Scheduler's as_* functions are guaranteed
        // registered by then (AS bootstraps on plugins_loaded priority 0).
        add_action( 'init', [ $this, 'maybe_schedule' ] );
        add_action( self::TICK_HOOK, [ $this, 'tick' ] );
    }

    // ── Scheduling ──────────────────────────────────────────────────

    /** Action Scheduler present? (It ships inside WooCommerce.) */
    public static function is_available() {
        return function_exists( 'as_schedule_recurring_action' )
            && function_exists( 'as_next_scheduled_action' );
    }

    /** Is the recurring tick scheduled (or running right now)? */
    public static function is_scheduled() {
        if ( ! self::is_available() ) { return false; }
        // as_next_scheduled_action returns a timestamp, false, or true
        // (true = running at this moment) — all we surface is the boolean.
        return (bool) as_next_scheduled_action( self::TICK_HOOK );
    }

    public function maybe_schedule() {
        // Action Scheduler missing is NOT a silent no-op: the admin panel's
        // Pull Sync card reads is_available() and shows an explicit
        // "unavailable" row (admin/views/settings.php).
        if ( ! self::is_available() ) { return; }
        if ( as_next_scheduled_action( self::TICK_HOOK ) ) { return; }
        // $unique=true: two concurrent requests can BOTH pass the pre-check
        // above (read-then-schedule race) and register two recurring ticks
        // — double polling forever. AS ≥3.4 refuses the duplicate itself;
        // on an older AS the surplus arg is silently ignored by PHP and
        // the pre-check remains the (imperfect) guard.
        as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::TICK_HOOK, [], self::AS_GROUP, true );
    }

    // ── The tick ────────────────────────────────────────────────────

    /**
     * One poll cycle. NEVER throws out of the tick — an exception here
     * would mark the Action Scheduler action failed and spam its log;
     * the next tick is the retry mechanism.
     */
    public function tick() {
        try {
            $this->run_tick();
        } catch ( Throwable $e ) {
            CashFlow_Plugin::log( 'sync_pull_poll', 'store', 0, 'error', 'Tick crashed: ' . $e->getMessage() );
            self::update_stats( [ 'last_error' => 'Tick crashed: ' . $e->getMessage() ] );
        }
    }

    private function run_tick() {
        // Bail fast when not configured — the same option class-advance
        // reads for its api() calls. Not an error: an unconnected store
        // has nothing to pull, and the panel already says "Not connected".
        $secret = get_option( 'cashflow_connection_secret', '' );
        if ( empty( $secret ) ) { return; }

        // Same transport + auth as class-advance's api(): the connection
        // secret rides as `Authorization: Bearer <secret>` via
        // CashFlow_Plugin::api_request(). Never Authorization: Basic — WP
        // core's Application Passwords eats Basic on custom namespaces;
        // irrelevant outbound, but the convention stands app-wide.
        $poll_body = [
            'version'  => CASHFLOW_VERSION,
            'limit'    => self::POLL_LIMIT,
            'supports' => self::SUPPORTS,
        ];
        // ABSENT means "not known this poll" (the backend keeps whatever it
        // already stored) — so a tick that could not read WC's gateways at
        // all must never send the key, let alone send it empty. An EMPTY
        // array is a real, positive report ("this store has no enabled
        // gateway right now") and is sent.
        $gateways = self::enabled_gateways();
        if ( null !== $gateways ) {
            $poll_body['gateways'] = $gateways;
        }

        $recent = CashFlow_Orders::recent( $secret );
        if ( null !== $recent ) { $poll_body['recent_orders'] = $recent; }

        $res = CashFlow_Plugin::api_request( '/plugin/sync/poll', 'POST', $poll_body, $secret );
        CashFlow_Connection::note_answer( $res, $secret );

        if ( empty( $res['ok'] ) ) {
            $why = self::describe_failure( $res );
            CashFlow_Plugin::log( 'sync_pull_poll', 'store', 0, 'error', 'Poll failed: ' . $why );
            self::update_stats( [ 'last_error' => 'Poll failed: ' . $why ] );
            return; // next tick retries
        }

        // An answer with no work in it is still a successful poll. It updates
        // the stats option only, never the sync log (one row a minute would
        // drown the Activity tab). last_error stays until a newer one replaces
        // it: a quiet minute must not hide what went wrong before it.
        self::update_stats( [ 'last_poll_at' => gmdate( 'c' ) ] );

        $states = ( is_array( $res['data'] ) && isset( $res['data']['order_states'] ) && is_array( $res['data']['order_states'] ) )
            ? $res['data']['order_states']
            : [];

        foreach ( $states as $state ) {
            if ( ! is_array( $state ) || empty( $state['order_id'] ) || empty( $state['version'] ) ) {
                // Without these there is nothing to answer about.
                CashFlow_Plugin::log( 'sync_pull_apply', 'order', 0, 'error', 'Skipped an order with no order_id or version' );
                continue;
            }
            // Each in its own try/catch: one bad order must not stop the others.
            try {
                $result = CashFlow_Order_State::apply( $state );
            } catch ( Throwable $e ) {
                $result = [ 'outcome' => 'failed', 'error' => 'Apply crashed: ' . $e->getMessage() ];
            }
            $this->ack( $secret, $state, $result );
        }

        $commands = ( is_array( $res['data'] ) && isset( $res['data']['commands'] ) && is_array( $res['data']['commands'] ) )
            ? $res['data']['commands']
            : [];

        foreach ( $commands as $command ) {
            if ( ! is_array( $command ) || empty( $command['command_id'] ) ) {
                CashFlow_Plugin::log( 'sync_pull_command', 'order', 0, 'error', 'Skipped a command with no command_id' );
                continue;
            }
            try {
                $result = $this->run_command( $command );
            } catch ( Throwable $e ) {
                $result = [ 'outcome' => 'failed', 'error' => [ 'code' => 'exception', 'message' => 'Command crashed: ' . $e->getMessage() ] ];
            }
            $this->ack_command( $secret, $command, $result );
        }

        if ( isset( $res['data']['courier_details'] ) && is_array( $res['data']['courier_details'] ) ) {
            CashFlow_Courier_Details::run( $res['data']['courier_details'], $secret );
        }

        if ( is_array( $res['data'] ) ) {
            CashFlow_Orders::after_poll( $res['data'], $recent, $secret );
        }
    }

    // ── Commands ────────────────────────────────────────────────────

    /**
     * Run one command. Only a kind AND capability this build declares is run;
     * anything else is acked `unsupported` — loudly, so a backend that sent
     * work we never declared learns about it instead of waiting forever.
     *
     * @return array { outcome, order?, error?: { code, message } }
     */
    private function run_command( array $command ) {
        $kind       = isset( $command['kind'] ) ? (string) $command['kind'] : '';
        $capability = isset( $command['capability'] ) ? (string) $command['capability'] : '';

        if ( 'order.create' !== $kind || 'order.create@1' !== $capability || ! in_array( $capability, self::SUPPORTS, true ) ) {
            return [ 'outcome' => 'unsupported', 'error' => [ 'code' => 'unsupported_command',
                'message' => sprintf( 'This plugin (v%s) does not run %s / %s.', CASHFLOW_VERSION, $kind ?: '?', $capability ?: '?' ) ] ];
        }

        $applier = self::get_applier();
        if ( ! $applier ) {
            return [ 'outcome' => 'failed', 'error' => [ 'code' => 'applier_unavailable', 'message' => 'WooCommerce REST controllers unavailable' ] ];
        }
        return $applier->create( $command );
    }

    /**
     * Ack one command. Like the job ack, a failed ack is logged and NOT
     * retried here: the backend's lease expiry redelivers the command, and
     * create()'s idempotency lookup answers `already_created` — that is
     * exactly the case the key exists for.
     */
    private function ack_command( $secret, array $command, array $result ) {
        $outcome = (string) $result['outcome'];
        $body = [
            'command_id'      => (string) $command['command_id'],
            'idempotency_key' => isset( $command['idempotency_key'] ) ? (string) $command['idempotency_key'] : '',
            'outcome'         => $outcome,
        ];
        if ( isset( $result['order'] ) ) { $body['order'] = $result['order']; }
        if ( isset( $result['error'] ) ) { $body['error'] = $result['error']; }

        $res = CashFlow_Plugin::api_request( '/plugin/commands/ack', 'POST', $body, $secret );

        $wc_id = isset( $result['order']['id'] ) ? (int) $result['order']['id'] : 0;
        $num   = isset( $command['order']['order_number'] ) ? (string) $command['order']['order_number'] : '';
        $why   = isset( $result['error']['message'] ) ? (string) $result['error']['message'] : '';
        self::bump_outcome( $outcome, $why );
        if ( 'created' === $outcome || 'already_created' === $outcome ) {
            CashFlow_Plugin::log( 'sync_pull_command', 'order', $wc_id, 'success',
                ( 'created' === $outcome ? 'Created ' : 'Already created ' ) . $num . ' (command ' . $body['command_id'] . ')' );
        } else {
            CashFlow_Plugin::log( 'sync_pull_command', 'order', $wc_id, 'error',
                $outcome . ' ' . $num . ': ' . ( isset( $result['error']['code'] ) ? $result['error']['code'] . ' — ' : '' ) . $why
                . ' (command ' . $body['command_id'] . ')' );
        }

        if ( empty( $res['ok'] ) ) {
            $fail = self::describe_failure( $res );
            CashFlow_Plugin::log( 'sync_pull_ack', 'order', $wc_id, 'error', 'Ack failed for command ' . $body['command_id'] . ' (' . $outcome . '): ' . $fail );
            self::update_stats( [ 'last_error' => 'Ack failed: ' . $fail ] );
        }
    }

    // ── Ack ─────────────────────────────────────────────────────────

    /**
     * Answer for one order. A failed answer is logged and NOT retried here:
     * CashFlow sends the same version again, and it is `already_applied` then.
     */
    private function ack( $secret, array $state, array $result ) {
        $order_id = isset( $state['external_id'] ) ? (int) $state['external_id'] : 0;
        $outcome  = $result['outcome'];
        $which    = ' (version ' . $state['version'] . ')';

        $body = [ 'order_id' => (string) $state['order_id'], 'version' => $state['version'] ] + $result;
        $res  = CashFlow_Plugin::api_request( '/plugin/sync/ack', 'POST', $body, $secret );

        $error = isset( $result['error'] ) ? (string) $result['error'] : '';
        self::bump_outcome( $outcome, $error );
        if ( 'applied' === $outcome ) {
            CashFlow_Plugin::log( 'sync_pull_apply', 'order', $order_id, 'success', 'Applied the change from CashFlow' . $which );
        } elseif ( 'already_applied' === $outcome ) {
            CashFlow_Plugin::log( 'sync_pull_apply', 'order', $order_id, 'success', 'Already applied, nothing to do' . $which );
        } else {
            CashFlow_Plugin::log( 'sync_pull_apply', 'order', $order_id, 'error', $outcome . ': ' . $error . $which );
        }

        if ( empty( $res['ok'] ) ) {
            $why = self::describe_failure( $res );
            CashFlow_Plugin::log( 'sync_pull_ack', 'order', $order_id, 'error', 'Answer not received by CashFlow, ' . $outcome . $which . ': ' . $why );
            self::update_stats( [ 'last_error' => 'Ack failed: ' . $why ] );
        }
    }

    // ── The applier (WC's own REST machinery) ───────────────────────

    /**
     * CashFlow_Order_Applier extends WC_REST_Orders_Controller, so its
     * file can only be parsed once that class is loadable. WC's autoloader
     * (registered when the WooCommerce main file loads) resolves it via
     * class_exists; if that fails, booting the REST server makes WC load
     * its controllers. Still missing: the answer is `failed` with a named
     * reason, never a silent skip.
     */
    public static function get_applier() {
        if ( ! class_exists( 'WC_REST_Orders_Controller' ) && function_exists( 'rest_get_server' ) ) {
            rest_get_server(); // fires rest_api_init; idempotent, WC loads its REST controllers
        }
        if ( ! class_exists( 'WC_REST_Orders_Controller' ) ) {
            return null;
        }
        if ( ! class_exists( 'CashFlow_Order_Applier' ) ) {
            require_once CASHFLOW_PLUGIN_DIR . 'includes/class-order-applier.php';
        }
        return new CashFlow_Order_Applier();
    }

    /**
     * The store's own enabled payment gateways, reported on every poll so the
     * order editor can offer exactly these — never a fixed cod/bacs stand-in
     * (Golden Rule #6: a store that has not been asked says so; nothing here
     * invents an answer for it).
     *
     * DELIBERATELY `enabled`, never get_available_payment_gateways(): the
     * latter depends on a cart/checkout context (currency, shipping zone,
     * customer country) and returns NOTHING when this runs on a cron tick —
     * it would report every store as having zero payment methods.
     *
     * Never throws. A failure reading WC's gateway LIST AT ALL (WC not ready,
     * WC()->payment_gateways() unreadable) is answered as null — the "not
     * known this poll" signal the caller uses to omit the key entirely,
     * distinct from a genuine empty list. A single MISBEHAVING gateway (its
     * get_title() throws) is caught PER GATEWAY and still reported, with its
     * id standing in for the title — the plan's own "update the plugin" reply
     * would otherwise mislead a merchant who already has (final review M5:
     * one broken gateway must not silence every other one that works).
     *
     * Bounds (matched on the backend, so the two sides can never disagree
     * about what a report means): at most 50 entries, in WooCommerce's own
     * gateway order; control characters (U+0000-U+001F, U+007F) stripped from
     * both id and title before anything is measured; id trimmed, 1–100 chars,
     * duplicate ids keep the first seen; title trimmed, empty → the id, over
     * 200 chars → cut to 200 (in CHARACTERS, never bytes).
     *
     * @return array|null [ [ 'id' => string, 'title' => string ], ... ] or null.
     */
    public static function enabled_gateways() {
        try {
            if ( ! function_exists( 'WC' ) || ! is_callable( [ WC(), 'payment_gateways' ] ) ) {
                return null;
            }
            $pg = WC()->payment_gateways();
            if ( ! $pg || ! is_callable( [ $pg, 'payment_gateways' ] ) ) {
                return null;
            }
            $gateways = $pg->payment_gateways();
            if ( ! is_array( $gateways ) ) {
                return null;
            }
        } catch ( Throwable $e ) {
            return null;
        }

        $out  = [];
        $seen = [];
        foreach ( $gateways as $key => $g ) {
            if ( count( $out ) >= 50 ) { break; }
            if ( ! is_object( $g ) ) { continue; }
            try {
                $enabled = isset( $g->enabled ) ? (string) $g->enabled : '';
                if ( 'yes' !== $enabled ) { continue; }

                // The array key is WC's own indexing (normally the gateway
                // id itself); fall back to the object's own ->id when the
                // key is not usable as one (e.g. a plain numeric list).
                $id = ( is_string( $key ) && '' !== $key ) ? $key : (string) ( $g->id ?? '' );
                $id = trim( self::strip_control_chars( $id ) );
                if ( '' === $id || mb_strlen( $id, 'UTF-8' ) > 100 ) { continue; }
                if ( isset( $seen[ $id ] ) ) { continue; } // duplicate ids keep the first
                $seen[ $id ] = true;

                // A broken gateway's get_title() must not cost it — or any
                // gateway after it — its place in the report (final review
                // M5). It is still reported; its id stands in for the title,
                // same as an empty one.
                try {
                    $title = is_callable( [ $g, 'get_title' ] ) ? (string) $g->get_title() : '';
                } catch ( Throwable $e ) {
                    $title = '';
                }
                $title = trim( self::strip_control_chars( $title ) );
                if ( '' === $title ) { $title = $id; }
                // Counted and cut in characters, never bytes: a byte cut can
                // split an Urdu character, and one invalid byte sequence makes
                // the whole poll body unencodable.
                if ( mb_strlen( $title, 'UTF-8' ) > 200 ) { $title = mb_substr( $title, 0, 200, 'UTF-8' ); }

                $out[] = [ 'id' => $id, 'title' => $title ];
            } catch ( Throwable $e ) {
                continue; // one broken gateway must not stop the rest reporting
            }
        }
        return $out;
    }

    /**
     * U+0000-U+001F (the C0 controls) and U+007F (DEL), stripped before
     * anything is measured or stored (final review M3/M6, matched on the
     * backend). None of these is something a merchant typed into a gateway's
     * id or title on purpose, and a stray one can make the store JSON the
     * poll body carries it in unencodable.
     */
    private static function strip_control_chars( string $s ): string {
        return preg_replace( '/[\x00-\x1F\x7F]/', '', $s );
    }

    /**
     * The human title for a gateway id, looked up from the live gateways so
     * the order shows the store's own wording. Falls back to the id — a raw
     * "cod" label beats an empty one.
     */
    public static function payment_method_title( $method_id ) {
        if ( function_exists( 'WC' ) && is_callable( [ WC(), 'payment_gateways' ] ) && WC()->payment_gateways() ) {
            $gateways = WC()->payment_gateways()->payment_gateways();
            if ( isset( $gateways[ $method_id ] ) && is_callable( [ $gateways[ $method_id ], 'get_title' ] ) ) {
                $title = (string) $gateways[ $method_id ]->get_title();
                if ( '' !== $title ) { return $title; }
            }
        }
        return (string) $method_id;
    }

    // ── Failure wording ─────────────────────────────────────────────

    /** One line naming why an api_request failed (status + backend message). */
    public static function describe_failure( $res ) {
        if ( ! empty( $res['data']['error'] ) && is_string( $res['data']['error'] ) ) {
            $status = isset( $res['status'] ) ? (int) $res['status'] : 0;
            return 'HTTP ' . $status . ': ' . $res['data']['error'];
        }
        if ( ! empty( $res['error'] ) ) {
            return (string) $res['error']; // transport failure (WP_Error message)
        }
        $status = isset( $res['status'] ) ? (int) $res['status'] : 0;
        return 0 === $status ? 'CashFlow could not be reached (transport failure)' : 'HTTP ' . $status;
    }

    // ── Stats (bounded option: counters + timestamps + last error) ──

    private static function stats() {
        $s = get_option( self::STATS_OPTION, [] );
        return is_array( $s ) ? $s : [];
    }

    private static function update_stats( $patch ) {
        // autoload=false: this option is rewritten every tick and is only
        // read by the admin panel + /status — it has no place in alloptions.
        update_option( self::STATS_OPTION, array_merge( self::stats(), $patch ), false );
    }

    private static function bump_outcome( $outcome, $error ) {
        $s   = self::stats();
        $key = $outcome . '_count';
        $s[ $key ]             = (int) ( $s[ $key ] ?? 0 ) + 1;
        $s['last_ack_outcome'] = $outcome;
        if ( '' !== $error ) { $s['last_error'] = $error; }
        update_option( self::STATS_OPTION, $s, false );
    }

    // ── Status surfaces (admin panel + public /status) ──────────────

    /** ISO timestamp of the last successful poll, or null. */
    public static function last_poll_at() {
        $s = self::stats();
        return ! empty( $s['last_poll_at'] ) ? (string) $s['last_poll_at'] : null;
    }

    /** Everything the admin panel's Pull Sync card renders. No secrets. */
    public static function status_summary() {
        $s = self::stats();
        return [
            'available'        => self::is_available(),
            'scheduled'        => self::is_scheduled(),
            'last_poll_at'     => self::last_poll_at(),
            'last_ack_outcome' => ! empty( $s['last_ack_outcome'] ) ? (string) $s['last_ack_outcome'] : '',
            'applied_count'    => (int) ( $s['applied_count'] ?? 0 ),
            'last_error'       => ! empty( $s['last_error'] ) ? (string) $s['last_error'] : '',
        ];
    }
}
