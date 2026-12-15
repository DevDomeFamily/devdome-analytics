<?php
/**
 * Admin page — a server-rendered DevDome Suite (`.dd-app`) screen: connection status,
 * today's headline stats (fetched async via REST so the page never blocks on the backend),
 * tracking switches, and account actions. The full dashboard lives on DevDome.
 * Styling comes from the built Tailwind bundle in assets/devdome-tools-tw.css.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/devdome-tools-menu.php';

class DEVDALYT_Admin {

	const PAGE = 'devdome-analytics';

	/**
	 * REST key + label + description for each tracking switch (order = display order).
	 * The option name deliberately does NOT live here: the current value is read from
	 * build_state(), where every get_option() key is a literal at its call site.
	 */
	const SWITCHES = array(
		array( 'tracking', 'Enable Tracking', 'Master switch. Sends pageviews to DevDome to power your dashboard.', 'Off means no pageview leaves the site and the dashboard stops updating. Only anonymous page, referrer, country, device and browser data is sent, never names or emails. A visitor IP address travels only when your own server relays an event (outbound clicks, First-Party Delivery), so location and per-visitor counts stay correct; the plugin never stores it.' ),
		array( 'clicks', 'Track Clicks', 'Record clicks on the page.', 'Every click on a link or button is counted per page, so you can see which elements get used. Only the element and the page are sent, nothing personal.' ),
		array( 'outbound', 'Track Outbound Links', 'Record clicks that leave your site.', 'Clicks on links to other sites are recorded with their destination, which powers the exit links report. Off means the outbound click numbers stay empty.' ),
		array( 'ai', 'Track AI Referrals', 'Detect visits referred by AI assistants (ChatGPT, Perplexity, …).', 'Visits arriving from ChatGPT, Perplexity, Claude, Gemini and similar assistants are labelled as AI referrals, so you can see how much traffic AI answers bring you.' ),
		array( 'bots', 'Track Bot Visits', 'Record known crawler / bot hits.', 'Known crawlers and bots, including search engines, SEO tools and AI crawlers, are recorded separately from human visitors. Off means bots are dropped entirely and the bots report stays empty. Human numbers are never inflated either way.' ),
		array( 'dnt_admins', 'Do Not Track Admins', 'Skip tracking for logged-in administrators.', 'Logged-in administrators are not counted, so your own editing sessions do not inflate the visitor numbers.' ),
		array( 'dnt', 'Respect Do Not Track', 'Honor the browser "Do Not Track" signal.', 'Browsers that send the Do Not Track signal are not tracked at all. Some privacy laws expect this. The cost is a slightly lower visitor count.' ),
		// The consent warning is part of the switch, not buried in a doc. Off by default on new
		// sites: DevDome then writes NOTHING to a visitor's device and needs no cookie banner.
		array( 'returning',  'Track Returning Visitors', 'Off by default. The page tracker then stores nothing on the visitor\'s device (the outbound-click detector keeps an anonymous random id of its own).', 'Sets a first-party cookie so the same visitor is recognised across days, and clicks can be tied back to their visit (needed for affiliate attribution). You may need visitor consent for this. Leave it off and DevDome stores nothing on your visitors\' devices.' ),
		// Honest claim on purpose: "most, not all" - never advertise a full ad-block bypass.
		array( 'first_party', 'First-Party Delivery (Ad-Block Resistant)', 'Serves the tracker from your own domain, so most ad blockers cannot drop it.', 'Serves the tracking script from your own domain and relays events through your site server-side, using randomized names unique to your site. Ordinary ad blockers that block third-party analytics domains cannot drop it, so you count visitors they normally hide. Bypasses most, not all, blockers. Works alongside caching and speed plugins without configuration.' ),
	);

	/** Info icon with the long explanation in a hover box; the visible hint stays one line. */
	public static function tip( $text ) {
		echo '<span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">' . esc_html( $text ) . '</span></span>';
	}

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_devdalyt_connect_go', array( $this, 'handle_connect_go' ) );
	}

	/**
	 * The user pressed "Connect your DevDome account" — the ONE place the connect handshake
	 * starts. No request leaves the site before this explicit, nonce-checked action: the page
	 * render itself never contacts DevDome. Registers the connect request (site-authenticated),
	 * stashes its single-use nonce in a transient, and sends the browser to devdome.com with
	 * only the opaque handle.
	 */
	public function handle_connect_go() {
		if ( ! current_user_can( devdalyt_connect_cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'devdome-analytics' ) );
		}
		check_admin_referer( 'devdalyt_connect_go' );
		devdalyt_db_guard_begin(); // window (DESIGN.md 24); the handler always exits by redirect
		$clean = admin_url( 'admin.php?page=devdome-analytics' );
		if ( DEVDALYT_Analytics::is_connected( false ) ) {
			wp_safe_redirect( $clean ); // already linked: disconnect first, never relink over a live account (DeepSeek round 10, same as the ability)
			exit;
		}
		// Suite-shared consent stamp: this click is the explicit opt-in that first allows the
		// shared hub's account check (devdcorev1_connection_state) to verify remotely. Proved
		// (DESIGN.md 24.5): a stamp that did not land means no remote check would ever run.
		if ( ! devdalyt_option_write( 'devdcorev1_connect_started', time() ) ) {
			wp_safe_redirect( add_query_arg( array( 'dd_error' => 'start', 'dd_why' => rawurlencode( substr( devdalyt_db_guard_message(), 0, 200 ) ) ), $clean ) );
			exit;
		}
		$start = ( new DEVDALYT_API() )->connect_start( $clean );
		if ( empty( $start['ok'] ) ) {
			// Carry the reason (25 Oct 2026, cointrix.infinityfree.io): "could not reach DevDome" hid a 401 whose real
			// cause was the host answering every server request with a JavaScript cookie wall, so the connect proof
			// was never readable. One GET of our own proof address tells the two apart; 'host-wall' renders its own line.
			$why = isset( $start['message'] ) ? (string) $start['message'] : '';
			if ( 401 === ( isset( $start['code'] ) ? (int) $start['code'] : 0 ) && self::connect_proof_walled() ) { // only for "not proved": a busy server or a network error keeps its own words
				$why = 'host-wall ' . $why; // the server's own reason stays on the screen
			}
			wp_safe_redirect( add_query_arg( array( 'dd_error' => 'start', 'dd_why' => rawurlencode( substr( sanitize_text_field( $why ), 0, 160 ) ) ), $clean ) );
			exit;
		}
		if ( ! set_transient( 'devdalyt_conn_' . $start['request_token'], $start['nonce'], DEVDALYT_API::CONNECT_WAIT ) || get_transient( 'devdalyt_conn_' . $start['request_token'] ) !== $start['nonce'] ) {
			// The return leg cannot be matched without it (review 2026-09-11): say so instead of sending the admin away.
			wp_safe_redirect( add_query_arg( array( 'dd_error' => 'start', 'dd_why' => rawurlencode( 'this site could not store the connect request (database or object cache)' ) ), $clean ) );
			exit;
		}
		$account_url = defined( 'DEVDALYT_DEFAULT_ACCOUNT_URL' ) ? DEVDALYT_DEFAULT_ACCOUNT_URL : 'https://devdome.com';
		// wp_redirect (not wp_safe_redirect): devdome.com is an external, known-fixed host.
		wp_redirect( $account_url . '/connect/?' . http_build_query( array( 'rt' => $start['request_token'] ) ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed first-party host, never user input.
		exit;
	}

	public function add_menu() {
		// "Stats visible to" roles (1.1.8) reach the screen with 'read'; WordPress then hangs the DevDome menu on this
		// submenu for them (the suite overview stays manage_options). Everyone else keeps manage_options.
		$cap = current_user_can( 'manage_options' ) ? 'manage_options' : ( devdalyt_can_view_stats() ? 'read' : 'manage_options' );
		add_submenu_page(
			DEVDCOREV1_TOOLS_MENU_SLUG,
			__( 'DevDome Analytics', 'devdome-analytics' ),
			__( 'Analytics', 'devdome-analytics' ),
			$cap,
			self::PAGE,
			array( $this, 'render' ),
			1
		);
	}

	public function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		$css = DEVDALYT_DIR . 'assets/devdome-tools-tw.css';
		$ver = file_exists( $css ) ? (string) filemtime( $css ) : DEVDALYT_VERSION;
		wp_enqueue_style( 'devdalyt-ui', DEVDALYT_URL . 'assets/devdome-tools-tw.css', array(), $ver );
		wp_enqueue_style( 'dashicons' );

		// Screen behaviour ships as a real enqueued file — no <script> block in the markup.
		$js   = DEVDALYT_DIR . 'assets/da-admin.js';
		$jver = file_exists( $js ) ? (string) filemtime( $js ) : DEVDALYT_VERSION;
		wp_enqueue_script( 'devdalyt-admin', DEVDALYT_URL . 'assets/da-admin.js', array(), $jver, true );
		if ( function_exists( 'devdcorev1_error_report_assets' ) ) {
			devdcorev1_error_report_assets(); // "Report this error" on error banners and failed actions (core 1.7.0)
		}

		// Page-scoped tweaks on top of the shared stylesheet (kept out of the markup —
		// no inline <style> blocks on the screen). The built bundle here predates the
		// suite tab bar / sticky footer classes, so they ride along inline.
		wp_add_inline_style( 'devdalyt-ui', self::inline_css() );
	}

	/** Page-scoped CSS attached to the shared stylesheet via wp_add_inline_style(). */
	private static function inline_css() {
		return '
			/* DESIGN.md 32: hero number tiles, ONE size in every plugin (Backup & Migration 1.0.1 = the reference, owner 5 Nov 2026). */
			.dd-app .dd-stats { gap:16px; } .dd-app .dd-stats .dd-stat { padding:14px 12px; } .dd-app .dd-stats .dd-stat-num { font-size:24px; line-height:24px; font-weight:700; }
			.dd-app .dd-stats .dd-stat-lbl { font-size:12px; line-height:16px; margin-top:6px; color:#374151; } .dd-app .dd-stats .dd-stat-sub { font-size:11px; line-height:1.5; margin-top:2px; color:#374151; }
			.dd-app .dd-tabs { display:flex; align-items:center; gap:4px; background:#fff; padding:0 24px; }
			.dd-app .bp-conn { display:flex; align-items:center; gap:16px; background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:18px 20px; margin-bottom:12px; box-shadow:0 1px 2px rgba(0,0,0,.05); flex-wrap:wrap; }
			.dd-app .bp-conn-ci { display:inline-flex; align-items:center; justify-content:center; width:46px; height:46px; border-radius:12px; background:linear-gradient(150deg,#3b82f6,#2563eb 55%,#1d4ed8); box-shadow:0 7px 15px -6px rgba(37,99,235,.6); flex:none; color:#fff; font-weight:800; letter-spacing:-1px; font-size:18px; }
			.dd-app .bp-conn-body { flex:1 1 320px; min-width:0; }
			.dd-app .bp-conn-body strong { display:block; font-size:14.5px; font-weight:700; color:#0f172a; }
			.dd-app .bp-conn-body span { font-size:12.5px; color:#475569; line-height:1.45; }
			.dd-app .bp-conn-body a { color:#2563eb; text-decoration:underline; }
			.dd-app .bp-conn-ctl { display:flex; flex-direction:column; gap:8px; flex:0 1 272px; }
			.dd-app .bp-conn-btn { display:inline-flex; align-items:center; justify-content:center; gap:6px; font-size:14px; font-weight:600; border-radius:8px; padding:10px 20px; text-decoration:none; cursor:pointer; line-height:1; border:1px solid transparent; white-space:nowrap; transition:.12s; }
			.dd-app .bp-conn-solid { width:100%; padding:9px 14px; color:#fff; background:#2563eb; border-color:#2563eb; box-shadow:0 4px 10px -3px rgba(37,99,235,.5); }
			.dd-app .bp-conn-solid:hover { background:#1d4ed8; border-color:#1d4ed8; }
			.dd-app .bp-conn-hint { margin:0; font-size:12px; color:#64748b; text-align:center; }
			.dd-app .dd-cgo-btn:hover { background:#1d4ed8 !important; border-color:#1d4ed8 !important; }
			.dd-app .dd-tab { display:inline-flex; align-items:center; gap:6px; padding:12px 16px; font-size:14px; font-weight:600; color:#6b7280; text-decoration:none; border-bottom:2px solid transparent; transition:color .15s,border-color .15s; }
			.dd-app .dd-tab:hover { color:#1f2937; }
			.dd-app .dd-tab.is-active { color:#4338ca; border-bottom-color:#4f46e5; }
			.dd-app .dd-tab .dashicons { font-size:16px; width:16px; height:16px; line-height:16px; }
			/* Tabs: active = underline only — never a focus square lingering after a click. */
			.dd-app .dd-tab:focus, .dd-app .dd-tab:focus-visible { outline:none; box-shadow:none; }
			/* Sticky save footer (content-width rounded card, same as the rest of the suite). */
			.dd-app .dd-footer { position:sticky; bottom:0; z-index:100; margin-top:32px; background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px 0 rgba(0,0,0,.05); }
			.dd-app .dd-footer-inner { display:flex; align-items:center; gap:16px; padding:12px 20px; }
			.dd-app .dd-footer-actions { display:flex; align-items:center; gap:10px; flex-wrap:wrap; flex-shrink:0; }
			.dd-app .dd-hint { display:block; margin-top:6px; font-size:12px; color:#6b7280; }
			.dd-app .dd-tip { position:relative; display:inline-flex; align-items:center; vertical-align:middle; margin-left:4px; }
			.dd-app .dd-tip .dashicons { cursor:help; color:#818cf8; font-size:15px; width:15px; height:15px; line-height:15px; }
			.dd-app .dd-tip:hover .dashicons { color:#4f46e5; }
			.dd-app .dd-tip-box { pointer-events:none; visibility:hidden; opacity:0; position:absolute; bottom:100%; left:50%; z-index:9999; margin-bottom:.5rem; width:max-content; max-width:280px; transform:translateX(-50%); border-radius:.5rem; border:1px solid #e0e7ff; background:#eef2ff; padding:.625rem; text-align:left; font-size:.75rem; line-height:1.625; font-weight:400; color:#3730a3; box-shadow:0 20px 25px -5px rgba(0,0,0,.1), 0 8px 10px -6px rgba(0,0,0,.1); transition:opacity .15s; }
			.dd-app .dd-tip:hover .dd-tip-box { visibility:visible; opacity:1; }
			/* Settings: option lists render vertically, one per row. */
			.dd-app .da-optlist { display:block; }
			.dd-app .da-optlist .dd-opt { display:flex; align-items:center; gap:6px; margin:0 0 8px; }
			.dd-app .da-optlist .dd-opt:last-child { margin-bottom:0; }
			/* 28 Oct 2026 (audit): phones. The header row and its action group wrap, the stats grid drops to two columns, so no screen scrolls sideways at 390 px. */
			.dd-app .da-head-row { flex-wrap:wrap; }
			.dd-app .da-head-actions { flex-wrap:wrap; }
			@media (max-width:600px) {
				.dd-app .da-head-actions { width:100%; margin-left:0; }
				.dd-app #da-grid { grid-template-columns:repeat(2,1fr) !important; }
				.dd-app .dd-tabs { flex-wrap:wrap; }
				/* hidden tooltip boxes (280 px, absolute) still count toward the page width on phones: pin them to the viewport instead */
				.dd-app .dd-tip-box { position:fixed; left:16px; right:16px; top:auto; bottom:auto; width:auto; max-width:none; transform:none; margin:0; }
			}
		';
	}

	/**
	 * State handed to the admin JS (also returned by the REST connect route).
	 *
	 * @return array<string,mixed>
	 */
	public static function build_state() {
		return array(
			'connected'      => DEVDALYT_Analytics::is_connected(),
			'domain'         => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'account_id'     => (string) get_option( 'devdcorev1_account_id', '' ),
			'account_email'  => (string) get_option( 'devdcorev1_account_email', '' ),
			'last_event_at'  => (string) get_option( 'devdalyt_last_event_sent_at', '' ),
			'plugin_version' => DEVDALYT_VERSION,
			'dashboard_url'  => (string) get_option( 'devdalyt_dashboard_url', DEVDALYT_DEFAULT_DASHBOARD_URL ),
			'settings'       => array(
				'tracking'            => (bool) get_option( 'devdalyt_tracking_enabled', true ),
				'clicks'              => (bool) get_option( 'devdalyt_click_tracking_enabled', true ),
				'outbound'            => (bool) get_option( 'devdalyt_outbound_tracking_enabled', true ),
				'ai'                  => (bool) get_option( 'devdalyt_ai_tracking_enabled', true ),
				'bots'                => (bool) get_option( 'devdalyt_bot_tracking_enabled', true ),
				'dnt_admins'          => (bool) get_option( 'devdalyt_dnt_admins', true ),
				'dnt'                 => (bool) get_option( 'devdalyt_respect_dnt', true ),
				'returning'           => (bool) get_option( 'devdalyt_returning_visitors', false ), // a missing row is cookieless, like the copy says (DeepSeek round 5)
				'first_party'         => (bool) get_option( 'devdalyt_first_party', false ),
				// Advisory only: drives the "included in Pro and up" note next to the switch.
				// fp_entitlement_cached() never touches the network — the old call fell through
				// to a 6s remote fetch on a cold cache, blocking this render (audit 2026-08-05).
				'first_party_allowed' => (bool) DEVDALYT_Tracker::fp_entitlement_cached()['ok'],
				// The service rejected this site's credential (token rotated / never synced):
				// delivery was auto-disabled and the switch shows a reconnect note.
				'first_party_auth_failed' => (bool) get_option( 'devdalyt_fp_auth_failed', false ),
				'debug'               => (bool) get_option( 'devdalyt_debug_mode', false ),
				'delete_on_uninstall' => (bool) get_option( 'devdalyt_delete_data_on_uninstall', false ),
			),
		);
	}

	/**
	 * Keep the LOCAL connection state honest against the service, both directions
	 * (owner 2026-08-05). One status call when the admin opens this screen, at most every
	 * 15 minutes, sending only the site id and its secret token:
	 *
	 *  - Locally NOT connected, service says the site is bound to an account: adopt it. A
	 *    site verified through the devdome.com wizard used to stay "not connected" here —
	 *    two truths, one confusing screen. An explicit local Disconnect STICKS (marker
	 *    below); only a new explicit connect clears it.
	 *  - Locally connected, service DEFINITIVELY rejects our credential (401/403): the site
	 *    was removed on the dashboard or its token was rotated — flip to disconnected and
	 *    say why, instead of showing green while every call fails. Network errors and 5xx
	 *    change NOTHING in either direction.
	 */
	private static function maybe_sync_remote_connection() {
		$site  = (string) get_option( 'devdcorev1_site_id', '' );
		$token = (string) get_option( 'devdcorev1_site_token', '' );
		if ( '' === $site || '' === $token ) {
			return;
		}
		// The sync ADOPTS or FLIPS the shared identity: only who may connect/disconnect may trigger it
		// (manage_network on a subdirectory multisite; DeepSeek round 3). The hub-reconnect lift below is
		// such a change too (DeepSeek round 6), so the check comes first. Others just see the stored state.
		if ( ! current_user_can( devdalyt_connect_cap() ) ) {
			return;
		}
		// A hub reconnect (the shared DevDome screen) is an explicit connect too: the core stamps
		// devdcorev1_connected_at then. A stamp NEWER than this plugin's own Disconnect clears the
		// stop markers, so the hub and this screen cannot disagree for good (Codex round 2).
		$stopped = get_option( 'devdalyt_user_disconnected', false );
		$stamp   = strtotime( (string) get_option( 'devdcorev1_connected_at', '' ) );
		if ( $stopped && is_numeric( $stopped ) && $stamp && $stamp > (int) $stopped && '' !== (string) get_option( 'devdcorev1_account_id', '' ) ) {
			// Every delete proved, in order; a lift that stops half way is retried on the next admin load (DeepSeek round 5).
			if ( devdalyt_option_delete( 'devdalyt_user_disconnected' )
				&& devdalyt_option_delete( 'devdalyt_remote_disconnected' )
				&& devdalyt_option_delete( 'devdcorev1_conn_state' ) ) { // a stale negative verdict would keep is_connected() false (DeepSeek round 3)
				delete_transient( 'devdcorev1_conn_checked' );
				DEVDALYT_Rest::purge_page_caches();
			}
		}
		// No call home before consent (wp.org guideline 7, Codex round 2): a never-connected site has an
		// auto-provisioned token, and its mere presence is not consent. Only after the owner pressed Connect
		// (devdcorev1_connect_started), a completed connect (account id) or a live connection does the screen ask.
		if ( '' === (string) get_option( 'devdcorev1_account_id', '' ) && '' === (string) get_option( 'devdcorev1_connect_started', '' ) && '' === (string) get_option( 'devdcorev1_connected_at', '' ) ) {
			return;
		}
		if ( false !== get_transient( 'devdalyt_remote_state_sync' ) ) {
			return;
		}
		set_transient( 'devdalyt_remote_state_sync', 1, 15 * MINUTE_IN_SECONDS );
		$connected = DEVDALYT_Analytics::is_connected();
		if ( ! $connected && get_option( 'devdalyt_user_disconnected', false ) ) {
			return;
		}
		$r = wp_remote_post( (string) get_option( 'devdalyt_status_endpoint', DEVDALYT_DEFAULT_STATUS_ENDPOINT ), array(
			'timeout' => 8,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'site_id' => $site, 'site_domain' => $site, 'site_token' => $token, 'v' => DEVDALYT_VERSION ) ), // v: the worker notes which plugin build reports (dashboard "Analytics installed" state)
		) );
		if ( is_wp_error( $r ) ) {
			return;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$b    = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( 200 === $code && is_array( $b ) && isset( $b['ok'] ) && true === $b['ok'] ) { // strict: {"ok":"false"} is not ok (DeepSeek round 5)
			$adopt = ! $connected && ! empty( $b['account_id'] ) && preg_match( '/^DD\d{8}$/', (string) $b['account_id'] );
			if ( ! $adopt ) {
				devdalyt_option_delete( 'devdalyt_remote_disconnected' ); // the service says connected and nothing changes locally
				return;
			}
			// An adoption keeps an EXISTING stop marker in place (Codex round 5): dropping it first and failing to
			// re-raise it made surviving stale identity rows read as connected under the old account.
			{
				// Adopt only when both halves landed (DESIGN.md 24.5). The stop marker is raised BEFORE the first
				// write and lowered only after the last one (Codex round 4): whatever fails in between, the site
				// stays "not connected" for every reader until a later sync completes the adoption.
				if ( ! devdalyt_option_write( 'devdalyt_remote_disconnected', 1 ) ) {
					return; // cannot protect the adoption: do not start it
				}
				if ( devdalyt_option_write( 'devdcorev1_account_id', (string) $b['account_id'] ) && devdalyt_option_write( 'devdcorev1_connected_at', gmdate( 'c' ) ) && devdalyt_option_delete( 'devdalyt_user_disconnected' ) ) {
					// The cached shared verdict outranks the stamp in is_connected(): drop it so the next read re-verifies (DeepSeek round 1).
					devdalyt_option_delete( 'devdcorev1_conn_state' );
					delete_transient( 'devdcorev1_conn_checked' );
					devdalyt_option_delete( 'devdalyt_remote_disconnected' ); // adoption complete only when this lands; else the next sync redoes it
					DEVDALYT_Rest::purge_page_caches(); // cached HTML must start carrying the tracker
				} else {
					devdalyt_db_guard_rebase(); // best-effort tidy past the failed query; the raised marker is what keeps the site honest
					devdalyt_option_delete( 'devdcorev1_account_id' );
					devdalyt_option_delete( 'devdcorev1_connected_at' );
				}
			}
			return;
		}
		// Definitive rejection while the screen says connected. Only the timestamp path can
		// be flipped locally; legacy hub-state installs keep their old behavior untouched.
		if ( $connected && ( 401 === $code || 403 === $code )
			&& '' !== (string) get_option( 'devdcorev1_connected_at', '' ) ) {
			// Marker first, then the stamp, then the cached verdict, every write proved (DeepSeek round 6): a surviving
			// "ok" verdict would keep is_connected_cached() true after the stamp went.
			if ( devdalyt_option_write( 'devdalyt_remote_disconnected', 1 )
				&& devdalyt_option_write( 'devdcorev1_connected_at', '' )
				&& devdalyt_option_delete( 'devdcorev1_conn_state' ) ) { // a cached "ok" verdict would keep painting Connected for up to 12 hours (DeepSeek round 1)
				delete_transient( 'devdcorev1_conn_checked' );
				DEVDALYT_Rest::purge_page_caches(); // stop serving the tracker from cached HTML
			}
		}
	}

	public function render() {
		if ( ! devdalyt_can_view_stats() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'devdome-analytics' ) );
		}
		$viewer = ! current_user_can( 'manage_options' ); // a "Stats visible to" role: the Overview tiles only, no Settings tab, no account, no connect
		// The page is built inside a guard window and buffered (DESIGN.md 24): a query that failed
		// while it was built gets a red banner on top instead of a screen that quietly shows defaults.
		devdalyt_db_guard_begin();
		ob_start();

		if ( ! $viewer ) {
			self::maybe_sync_remote_connection();
		}
		// Entitlement freshness on its own short gate: a plan change (upgrade OR downgrade)
		// must show on the First-Party row within minutes, not the 15-min connection cadence
		// or the day-long verdict cache. One cheap GET, admins-only, this screen only;
		// fp_entitlement() makes no request at all while the site is unconnected.
		$connected   = DEVDALYT_Analytics::is_connected( ! $viewer ); // a viewer's visit never rewrites the identity
		if ( ! $viewer && $connected && false === get_transient( 'devdalyt_fp_ent_sync' ) ) { // never before a connection exists (Codex round 2)
			set_transient( 'devdalyt_fp_ent_sync', 1, 2 * MINUTE_IN_SECONDS );
			DEVDALYT_Tracker::fp_entitlement( true );
		}
		$account_id  = (string) get_option( 'devdcorev1_account_id', '' );
		$dashboard   = (string) get_option( 'devdalyt_dashboard_url', DEVDALYT_DEFAULT_DASHBOARD_URL );
		$account_url = defined( 'DEVDALYT_DEFAULT_ACCOUNT_URL' ) ? DEVDALYT_DEFAULT_ACCOUNT_URL : 'https://devdome.com';
		$rest        = esc_url_raw( rest_url( 'devdome-analytics/v1/' ) );
		$nonce       = wp_create_nonce( 'wp_rest' );

		// One-click connect (two-sided, I9 P5): rendering this page makes NO request to DevDome.
		// The handshake starts only in handle_connect_go(), after the user presses the consent
		// button below — the form posts to admin-post.php, which registers the request and
		// forwards the browser with only an opaque token.
		$oauth_error = isset( $_GET['dd_error'] ) && is_string( $_GET['dd_error'] ) ? sanitize_text_field( wp_unslash( $_GET['dd_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by our own redirect
		$oauth_why   = isset( $_GET['dd_why'] ) && is_string( $_GET['dd_why'] ) ? sanitize_text_field( wp_unslash( $_GET['dd_why'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only detail from our own redirect
		$oauth_retry = isset( $_GET['dd_retry'] ) && is_string( $_GET['dd_retry'] ) ? sanitize_text_field( wp_unslash( $_GET['dd_retry'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- request token of the kept handshake
		$oauth_retry_url = '' !== $oauth_retry ? add_query_arg( array( 'page' => 'devdome-analytics', 'dd_connect' => 1, 'rt' => $oauth_retry ), admin_url( 'admin.php' ) ) : '';

		// ?tab= picks the initial active panel (hash + client-side switching take over after load).
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only tab selector
		if ( ! in_array( $tab, array( 'overview', 'settings' ), true ) ) {
			$tab = 'overview';
		}
		$excluded_roles = (array) get_option( 'devdalyt_excluded_roles', array() );
		$stats_roles    = array_map( 'strval', (array) get_option( 'devdalyt_stats_roles', array() ) );
		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		$roles = get_editable_roles();

		// key, label, accent hex, format — labels/colors/formats are 1:1 with the dashboard. 10 tiles = 2 rows of 5.
		$metrics = array(
			array( 'visitors',        'Visitors',             '#1967d2', 'int'  ),
			array( 'live',            'Live',                 '#188038', 'int'  ),
			array( 'bots',            'Bots',                 '#be123c', 'int'  ),
			array( 'clicks',          'Clicks',               '#8430ce', 'int'  ),
			array( 'pageviews',       'Pageviews',            '#0097a7', 'int'  ),
			array( 'ctr_visitors',    'CTR (Visitors)',       '#34a853', 'pct2' ),
			array( 'ctr_pageviews',   'CTR (Pageviews)',      '#137333', 'pct2' ),
			array( 'pages_per_visit', 'Pages Per Visit',      '#827717', 'dec2' ),
			array( 'avg_session',     'Avg Session Duration', '#e37400', 'mmss' ),
			array( 'bounce_rate',     'Bounce Rate',          '#d01884', 'pct1' ),
		);
		?>
		<div class="dd-app min-h-screen bg-gray-50 text-[#3c434a] font-sans text-[13px]"
		     id="da-app" data-rest="<?php echo esc_attr( $rest ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-dashboard="<?php echo esc_attr( $dashboard ); ?>" data-connected="<?php echo $connected ? '1' : '0'; ?>" data-version="<?php echo esc_attr( DEVDALYT_VERSION ); ?>">
			<div class="bg-white border-b border-gray-200 shadow-sm" style="position:sticky;top:var(--wp-admin--admin-bar--height,32px);z-index:100;">
				<div class="max-w-5xl px-6 py-4 flex items-center gap-3 da-head-row">
					<div class="p-1.5 rounded text-white inline-flex items-center justify-center" style="background:linear-gradient(135deg,#2563eb,#1d4ed8);">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
					</div>
					<h1 class="text-xl font-bold text-gray-800" style="margin:0;line-height:1.25;">DevDome Analytics</h1>
					<div class="da-head-actions" style="margin-left:auto;display:flex;align-items:center;gap:16px;font-size:13px;font-weight:600;color:#374151;">
						<span>Status: <span class="da-pill <?php echo $connected ? 'is-on' : 'is-off'; ?>" id="da-status"><?php echo $connected ? 'Connected' : 'Not connected'; ?></span></span>
						<?php if ( $connected && ! $viewer ) : ?>
							<a class="dd-btn-primary" href="<?php echo esc_url( $dashboard ); ?>" target="_blank" rel="noopener">View Full Analytics</a>
						<?php endif; ?>
						<a class="da-bug-btn" href="<?php echo esc_url( 'https://devdome.com/report-bug?plugin=devdome-analytics&v=' . DEVDALYT_VERSION ); ?>" target="_blank" rel="noopener noreferrer" title="Report a bug" style="width:36px;height:36px;border-radius:50px;border:1px solid #dadce0;background:#fff;display:grid;place-items:center;color:#5f6368;text-decoration:none;">
							<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m8 2 1.88 1.88"/><path d="M14.12 3.88 16 2"/><path d="M9 7.13v-1a3.003 3.003 0 1 1 6 0v1"/><path d="M12 20c-3.3 0-6-2.7-6-6v-3a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v3c0 3.3-2.7 6-6 6"/><path d="M12 20v-9"/><path d="M6.53 9C4.6 8.8 3 7.1 3 5"/><path d="M6 13H2"/><path d="M3 21c0-2.1 1.7-3.9 3.8-4"/><path d="M20.97 5c0 2.1-1.6 3.8-3.5 4"/><path d="M22 13h-4"/><path d="M17.2 17c2.1.1 3.8 1.9 3.8 4"/></svg>
						</a>
					</div>
				</div>
				<div class="dd-tabs max-w-5xl" style="margin:0;border-bottom:0;" role="tablist">
					<a class="dd-tab <?php echo 'overview' === $tab ? 'is-active' : ''; ?>" href="#overview" role="tab" data-dd-tab="overview"><span class="dashicons dashicons-visibility"></span> Overview</a>
					<?php if ( ! $viewer ) : ?>
					<a class="dd-tab <?php echo 'settings' === $tab ? 'is-active' : ''; ?>" href="#settings" role="tab" data-dd-tab="settings"><span class="dashicons dashicons-admin-generic"></span> Settings</a>
					<?php endif; ?>
				</div>
			</div>
			<main>
				<?php // Both panels render once; switching is instant client-side (hash-synced, ?tab= picks the landing panel). ?>
				<div class="dd-tabpanel<?php echo 'overview' === $tab ? ' is-active' : ''; ?>" data-dd-panel="overview" role="tabpanel">
				<div class="max-w-5xl px-6 py-6 space-y-8">

					<?php if ( ! $connected && $viewer ) : ?>
					<section>
						<div class="dd-card"><p style="margin:0;color:#374151;"><?php esc_html_e( 'This site is not connected to DevDome yet. Ask an administrator to connect it; the numbers appear here once it is.', 'devdome-analytics' ); ?></p></div>
					</section>
					<?php elseif ( ! $connected ) : ?>
					<!-- Connect card: the Bot Protection card 1:1 (badge, title, consent with links, button right) -->
					<section>
						<?php if ( get_option( 'devdalyt_remote_disconnected', false ) ) : ?>
							<p style="margin:0 0 20px;padding:10px 12px;background:#fef7e0;border:1px solid #f6e3a1;border-radius:8px;color:#7a5900;font-size:13px;">
								<?php esc_html_e( 'This site was disconnected on the DevDome dashboard (removed or its token was rotated). Connect again to resume tracking.', 'devdome-analytics' ); ?>
							</p>
							<?php endif; ?>
						<?php if ( '' !== $oauth_error ) : ?>
							<p style="margin:0 0 20px;padding:10px 12px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;color:#b91c1c;font-size:13px;">
								<?php
								echo esc_html(
									'verify' === $oauth_error ? 'We could not verify this site with DevDome. Please try again.'
									: ( 'badid' === $oauth_error ? 'That account did not look right. Please try again.'
									: ( 'start' === $oauth_error ? ( 0 === strpos( $oauth_why, 'host-wall' ) ? 'Your hosting answers server requests with a browser-only page (a JavaScript cookie wall), so DevDome cannot verify this site. This is a setting of the host, common on free hosting: ask the host to allow server-to-server requests to your site, or run the site on a host without that wall.' : 'The connection could not be started. Please try again.' )
									: 'That connect link expired. Please try again.' ) )
								);
								?>
								<?php $oauth_detail = trim( (string) preg_replace( '/^host-wall/', '', $oauth_why ) ); ?><?php if ( '' !== $oauth_detail ) : ?><br><span style="font-family:ui-monospace,Menlo,monospace;font-size:12px;">Detail: <?php echo esc_html( $oauth_detail ); ?></span><?php endif; ?>
								<?php if ( '' !== $oauth_retry_url ) : ?><br><a href="<?php echo esc_url( $oauth_retry_url ); ?>" style="font-weight:600;">Try again</a><?php endif; ?>
								<?php if ( function_exists( 'devdcorev1_error_report_button' ) ) : ?><br><?php echo devdcorev1_error_report_button( 'devdome-analytics', DEVDALYT_VERSION, 'Connect failed (' . $oauth_error . ')' . ( '' !== $oauth_why ? ': ' . $oauth_why : '' ), 'Analytics connect' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the core helper ?><?php endif; ?>
							</p>
							<?php endif; ?>
						<div class="bp-conn">
							<span class="bp-conn-ci">DD</span>
							<div class="bp-conn-body">
								<strong>Connect this site to your DevDome account</strong>
								<span>Opening this screen sends the site&rsquo;s domain and token to analytics.devdome.com to check the connection. Connect also sends the site URL and name, the admin email and the plugin, WordPress and PHP versions; tracking, once on, sends cookieless page views and clicks. See the readme&rsquo;s External services section for details. <a href="https://devdome.com/privacy-policy" target="_blank" rel="noopener noreferrer">Privacy Policy</a> &middot; <a href="https://devdome.com/terms-of-service" target="_blank" rel="noopener noreferrer">Terms of Service</a></span>
							</div>
							<div class="bp-conn-ctl" data-panel="account">
								<?php if ( current_user_can( devdalyt_connect_cap() ) ) : // the server refuses everyone else (DeepSeek round 9) ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
									<input type="hidden" name="action" value="devdalyt_connect_go">
									<?php wp_nonce_field( 'devdalyt_connect_go' ); ?>
									<button type="submit" class="bp-conn-btn bp-conn-solid">Connect your DevDome account</button>
								</form>
								<?php else : ?>
									<p style="margin:0;font-size:13px;color:#6b7280;"><?php esc_html_e( 'Connecting needs a network administrator on this network.', 'devdome-analytics' ); ?></p>
								<?php endif; ?>
								<p class="bp-conn-hint">Opens devdome.com to sign in, then links this site.</p>
							</div>
						</div>
					</section>
					<?php endif; ?>

					<!-- Overview (preview tiles render even before connecting, so the page isn't bare) -->
					<section>
						<div class="dd-sec-head">
							<span class="dashicons dashicons-visibility dd-ico"></span><h2 class="dd-h2">Overview</h2>
							<div class="dd-dd" data-name="da_range" style="margin-left:auto;width:140px;"><input type="hidden" name="da_range" value="1"><div class="dd-dd-trigger" tabindex="0"><span class="dd-dd-label">24 hours</span><svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg></div><div class="dd-dd-panel">
								<div class="dd-dd-opt is-selected" data-value="1">24 hours</div>
								<div class="dd-dd-opt" data-value="7">7 days</div>
								<div class="dd-dd-opt" data-value="30">30 days</div>
								<div class="dd-dd-opt" data-value="90">3 months</div>
								<div class="dd-dd-opt" data-value="365">12 months</div>
							</div></div>
						</div>
						<div class="dd-card">
								<div class="dd-stats" id="da-grid" style="grid-template-columns:repeat(5,1fr);display:grid;">
								<?php foreach ( $metrics as $m ) : ?>
									<div class="dd-stat">
										<div class="dd-stat-num" id="da-m-<?php echo esc_attr( $m[0] ); ?>" style="color:<?php echo esc_attr( $m[2] ); ?>;">—</div>
										<div class="dd-stat-lbl"><?php echo esc_html( $m[1] ); ?></div>
										<?php // (live is its own tile now; no per-tile subtext) ?>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
					</section>

					<?php if ( $connected && ! $viewer ) : ?>
					<!-- Account (management — only once connected; connecting lives in the hero above) -->
					<section>
						<div class="dd-sec-head"><span class="dashicons dashicons-admin-links dd-ico"></span><h2 class="dd-h2">DevDome Account</h2></div>
						<div class="dd-card">
							<?php if ( $connected && '' !== $account_id ) : ?>
							<p style="margin:0 0 14px;color:#374151;">Account ID: <strong><?php echo esc_html( $account_id ); ?></strong></p>
							<?php endif; ?>
							<div id="da-account-connected" style="display:<?php echo $connected ? 'flex' : 'none'; ?>;flex-wrap:wrap;gap:10px;">
								<?php if ( current_user_can( devdalyt_connect_cap() ) ) : // the REST routes refuse everyone else (DeepSeek round 11) ?>
								<button type="button" class="dd-btn" id="da-reset" style="order:2;">Reset Analytics</button>
								<button type="button" class="dd-btn-danger" id="da-disconnect" style="order:1;">Disconnect</button>
								<?php else : ?>
								<p style="margin:0;font-size:13px;color:#6b7280;"><?php esc_html_e( 'Disconnecting and resetting need a network administrator on this network.', 'devdome-analytics' ); ?></p>
								<?php endif; ?>
								<div id="da-disc-confirm" style="display:none;order:4;flex-basis:100%;width:100%;margin-top:8px;border-top:1px solid #f3f4f6;padding-top:14px;">
									<label class="dd-opt" style="font-weight:600;"><input type="checkbox" class="dd-check" id="da-purge"> Also delete my data on DevDome</label>
									<p class="description" style="margin:6px 0 12px;">Your data is kept and you can reconnect anytime. It&rsquo;s auto-deleted after 90 days of inactivity. Tick the box to delete it now (e.g. before removing the site for good).</p>
									<p style="margin:0 0 8px;color:#374151;">Type <strong>DISCONNECT</strong> to confirm.</p>
										<input type="text" id="da-disc-input" class="dd-input" autocomplete="off" placeholder="DISCONNECT" style="max-width:240px;margin-bottom:10px;">
										<div style="display:flex;gap:10px;">
											<button type="button" class="dd-btn-danger" id="da-disc-yes" disabled>Disconnect</button>
											<button type="button" class="dd-btn" id="da-disc-no">Cancel</button>
										</div>
								</div>
							</div>
							<div id="da-reset-confirm" style="display:none;margin-top:8px;border-top:1px solid #f3f4f6;padding-top:14px;">
									<p style="margin:0 0 8px;font-weight:600;color:#374151;">This permanently deletes all collected data and starts fresh — it can’t be undone.</p>
										<p style="margin:0 0 8px;color:#374151;">Type <strong>RESET</strong> to confirm.</p>
										<input type="text" id="da-reset-input" class="dd-input" autocomplete="off" placeholder="RESET" style="max-width:240px;margin-bottom:10px;">
										<div style="display:flex;gap:10px;">
											<button type="button" class="dd-btn-danger" id="da-reset-yes" disabled>Reset Analytics</button>
											<button type="button" class="dd-btn" id="da-reset-no">Cancel</button>
										</div>
								</div>
						</div>
					</section>
					<?php endif; ?>

				</div>
				</div>
				<?php if ( ! $viewer ) : ?>
				<div class="dd-tabpanel<?php echo 'settings' === $tab ? ' is-active' : ''; ?>" data-dd-panel="settings" role="tabpanel">
				<div class="max-w-5xl px-6 py-6 space-y-8">

					<!-- Tracking -->
					<section>
						<div class="dd-sec-head"><span class="dashicons dashicons-chart-bar dd-ico"></span><h2 class="dd-h2">Tracking</h2></div>
						<div class="dd-card">
							<table class="form-table"><tbody>
							<?php
							$state         = self::build_state();
							$switch_values = $state['settings'];
							$fp_connected  = ! empty( $state['connected'] );
							$fp_allowed    = ! empty( $switch_values['first_party_allowed'] );
							$fp_authfail   = ! empty( $switch_values['first_party_auth_failed'] );
							foreach ( self::SWITCHES as $sw ) :
								list( $key, $label, $desc, $long ) = $sw;
								$on     = ! empty( $switch_values[ $key ] );
								$frozen = ( 'first_party' === $key && ( ! $fp_connected || ! $fp_allowed ) ); ?>
								<?php
								// Service entitlement gate (every connected account since 28 Oct 2026): the reason sits in its own
								// full-width strip ABOVE the frozen row, never inside the value cell.
								if ( $frozen && ! $fp_connected ) : ?>
									<tr>
										<td colspan="2" style="padding:20px 0 16px;">
											<div style="display:flex;flex-wrap:wrap;align-items:center;gap:12px;">
												<?php if ( current_user_can( devdalyt_connect_cap() ) ) : // the server refuses everyone else (DeepSeek round 9) ?>
												<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
													<input type="hidden" name="action" value="devdalyt_connect_go">
													<?php wp_nonce_field( 'devdalyt_connect_go' ); ?>
													<button type="submit" class="dd-cgo-btn" style="display:inline-flex;align-items:center;justify-content:center;gap:6px;font-size:14px;font-weight:600;border-radius:8px;padding:10px 20px;text-decoration:none;cursor:pointer;line-height:1;white-space:nowrap;transition:.12s;color:#fff;background:#2563eb;border:1px solid #2563eb;box-shadow:0 4px 10px -3px rgba(37,99,235,.5);"><?php esc_html_e( 'Connect your DevDome account', 'devdome-analytics' ); ?></button>
												</form>
												<?php else : ?>
													<p style="margin:0;font-size:13px;color:#6b7280;"><?php esc_html_e( 'Connecting needs a network administrator on this network.', 'devdome-analytics' ); ?></p>
												<?php endif; ?>
												<span style="font-size:13px;color:#6b7280;"><?php esc_html_e( 'Requires a DevDome account.', 'devdome-analytics' ); ?></span>
											</div>
										</td>
									</tr>
								<?php elseif ( $frozen ) : ?>
									<tr>
										<td colspan="2" style="padding:20px 0 16px;">
											<p style="margin:0;font-size:13px;color:#6b7280;">
												<?php esc_html_e( 'Included with every connected DevDome account.', 'devdome-analytics' ); ?>
												<a href="https://devdome.com/pricing/" target="_blank" rel="noopener"><?php esc_html_e( 'See plans', 'devdome-analytics' ); ?></a>
											</p>
										</td>
									</tr>
								<?php endif; ?>
								<tr<?php echo $frozen ? ' style="opacity:.5;pointer-events:none;"' : ''; ?>>
									<th><?php echo esc_html( $label ); ?></th>
									<td>
										<label class="dd-opt"><input type="checkbox" class="dd-check" data-setting="<?php echo esc_attr( $key ); ?>" <?php checked( $on ); ?><?php disabled( $frozen ); ?>> Enable</label>
										<p class="dd-hint"><?php echo esc_html( $desc ); ?> <?php self::tip( $long ); ?></p>
										<?php if ( 'first_party' === $key && $fp_authfail ) : ?>
											<p class="description" style="color:#b91c1c;">
												<?php esc_html_e( 'DevDome rejected this site\'s credentials, so First-Party Delivery was switched off. Disconnect and reconnect the site, then enable it again.', 'devdome-analytics' ); ?>
											</p>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody></table>
						</div>
					</section>

					<!-- Excluded roles (saved via the sticky footer, not on change) -->
					<section>
						<div class="dd-sec-head"><span class="dashicons dashicons-groups dd-ico"></span><h2 class="dd-h2">Excluded roles</h2></div>
						<div class="dd-card">
							<div class="dd-opts da-optlist">
								<?php foreach ( $roles as $role => $info ) : ?>
									<label class="dd-opt"><input type="checkbox" class="dd-check" data-role="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $excluded_roles, true ) ); ?>> <?php echo esc_html( translate_user_role( $info['name'] ) ); ?></label>
								<?php endforeach; ?>
							</div>
							<p class="dd-hint">Logged-in users with these roles are never tracked. <?php self::tip( 'Visits by users who are logged in with one of the ticked roles are not sent to DevDome at all. Use it for editors and shop staff so internal work never shows up as traffic.' ); ?></p>
						</div>
					</section>

					<!-- Stats visible to (1.1.8; saved via the sticky footer with the excluded roles) -->
					<section>
						<div class="dd-sec-head"><span class="dashicons dashicons-chart-bar dd-ico"></span><h2 class="dd-h2">Stats visible to</h2></div>
						<div class="dd-card">
							<div class="dd-opts da-optlist">
								<?php foreach ( $roles as $role => $info ) : if ( 'administrator' === $role ) { continue; } ?>
									<label class="dd-opt"><input type="checkbox" class="dd-check" data-stats-role="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $stats_roles, true ) ); ?>> <?php echo esc_html( translate_user_role( $info['name'] ) ); ?></label>
								<?php endforeach; ?>
							</div>
							<p class="dd-hint">Logged-in users with these roles can open this screen and read the Overview numbers. <?php self::tip( 'Administrators always can. A ticked role sees the Overview tiles and the time range only: no Settings tab, no connect, disconnect or reset, and no link into the DevDome dashboard.' ); ?></p>
						</div>
					</section>

					<footer class="dd-footer">
						<div class="dd-footer-inner">
							<div class="dd-footer-actions">
								<button type="button" class="dd-btn-primary" id="da-save" style="gap:8px;"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"/><path d="M7 3v4a1 1 0 0 0 1 1h7"/></svg>Save Settings</button>
								<span id="da-saved-note" style="display:none;color:#059669;font-weight:600;font-size:13px;">Saved.</span>
							</div>
						</div>
					</footer>

				</div>
				</div>
				<?php endif; // ! $viewer ?>
			</main>
		</div>
		<?php
		$html = (string) ob_get_clean();
		if ( devdalyt_db_guard_failed() ) {
			$banner_text = __( 'A database query failed while this page was built, so what it shows may be incomplete or stale. Reload the page; if it keeps happening, check the database with your host.', 'devdome-analytics' );
			$report_btn  = function_exists( 'devdcorev1_error_report_button' ) ? devdcorev1_error_report_button( 'devdome-analytics', DEVDALYT_VERSION, 'Analytics page built over a failed database query: ' . devdalyt_redact( devdalyt_db_guard_error() ), 'Analytics page' ) : '';
			$banner      = '<div class="dd-banner" style="margin:16px 24px 0;padding:10px 12px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;color:#b91c1c;font-size:13px;">' . esc_html( $banner_text ) . $report_btn . '</div>';
			$html        = preg_replace( '/(<div class="dd-app[^>]*>)/', '$1' . $banner, $html, 1 );
		}
		devdalyt_db_guard_end();
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the buffered page, escaped where built
	}

	/**
	 * Does this site's own connect-proof address answer with a browser-only page? Some hosts (free hosting
	 * in particular) put a JavaScript cookie wall in front of every request that lacks their cookie, so
	 * DevDome's server can never read the proof and every connect start ends in a 401. One GET of the query
	 * form, the same spelling the server probes. Anything but a clear wall answers false, so this never
	 * masks another cause.
	 */
	private static function connect_proof_walled() {
		$r = wp_remote_get( home_url( '/?devdome-connect-proof=1' ), array( 'timeout' => 8, 'redirection' => 2 ) );
		if ( is_wp_error( $r ) ) {
			return false;
		}
		return self::proof_answer_is_wall( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
	}

	/** Pure classifier for the check above: a 200 whose body is a known browser check (same list as the worker) instead of the 64-hex proof. */
	public static function proof_answer_is_wall( $code, $body ) {
		if ( 200 !== (int) $code ) {
			return false;
		}
		$body = trim( substr( (string) $body, 0, 4096 ) );
		if ( preg_match( '/^[0-9a-f]{64}$/', $body ) ) {
			return false; // the proof is readable: the failure is something else
		}
		return 1 === preg_match( '~slowAES|/aes\.js|_cf_chl_opt|cf-chl-|<title>Just a moment|sgcaptcha|_Incapsula_Resource|ddos-guard|checking your browser~i', $body );
	}
}
