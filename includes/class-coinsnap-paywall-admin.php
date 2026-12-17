<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapCore\Admin\AjaxHandlers;
use CoinsnapCore\Admin\LogsPage;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Admin\TransactionsPage;
use CoinsnapCore\Auth\BTCPayAuthorizer;
use CoinsnapCore\Webhook\Registrar;

/**
 * The admin side on coinsnap-core: core's settings, transactions and logs screens under the plugin's menu,
 * core's BTCPay "Connect" flow, and the webhook connection (core's Registrar, only on requests by a user with
 * manage_options). The paywall post type and its meta box stay in Coinsnap_Paywall_Shortcode_Metabox.
 *
 * Menu (slugs of 1.3.3 kept): "Coinsnap Bitcoin Paywall" (coinsnap_paywall) opens the settings; "Paywall
 * Shortcodes"; "Transactions" (coinsnap_paywall-transactions); "Logs" (coinsnap_paywall-logs). Core sends the
 * admin back to coinsnap_paywall-settings after BTCPay's key page: a hidden page with the same settings screen.
 */
class Coinsnap_Paywall_Admin {

	/** Set once the webhook was connected (or tried) on an administrator's first admin page after the update. */
	const WEBHOOK_CHECKED = 'coinsnap_paywall_webhook_checked';

	const PAGES = [ 'coinsnap_paywall', 'coinsnap_paywall-settings', 'coinsnap_paywall-transactions', 'coinsnap_paywall-logs' ];

	/** Credentials whose change connects the webhook again. */
	const CREDENTIALS = [ 'payment_provider', 'coinsnap_store_id', 'coinsnap_api_key', 'coinsnap_api_base', 'btcpay_host', 'btcpay_store_id', 'btcpay_api_key' ];

	/** On plugins_loaded, after the update step. */
	public static function boot(): void {
		add_filter( 'coinsnap_core_transaction_sources', [ __CLASS__, 'transaction_sources' ], 10, 2 );
		add_filter( 'coinsnap_core_transaction_source_label', [ __CLASS__, 'transaction_source_label' ], 10, 3 );

		if ( coinsnap_paywall_core_ok() ) {
			// BTCPay "Generate API key": callback at ?paywall-btcpay-settings-callback (the endpoint 1.3.3 used), one-time
			// state issued to an administrator, key and store read from BTCPay, webhook connected by core at the end.
			BTCPayAuthorizer::register_callback( coinsnap_paywall_core() );
			add_action( 'template_redirect', [ __CLASS__, 'callback_without_state' ], 9 );
			// Saving the settings (options.php checks capability and nonce) connects the webhook.
			add_action( 'add_option_' . Coinsnap_Paywall_Security::OPTIONS, [ __CLASS__, 'credentials_added' ], 10, 2 );
			add_action( 'update_option_' . Coinsnap_Paywall_Security::OPTIONS, [ __CLASS__, 'credentials_changed' ], 10, 2 );
		}

		if ( is_admin() ) {
			add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
			add_action( 'admin_init', [ __CLASS__, 'admin_init' ] );
			add_action( 'admin_notices', [ __CLASS__, 'notices' ] );
			add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
			add_action( 'wp_ajax_coinsnap_paywall_reregister_webhook', [ __CLASS__, 'reregister_webhook' ] );
			add_action( 'admin_post_coinsnap_paywall_register_webhook', [ __CLASS__, 'connect_webhook_action' ] );
		}
	}

	/**
	 * A request to the BTCPay callback URL without a pending one-time state is sent to the settings page, as 1.3.3
	 * did, and nothing is saved. (Core alone answers 403; with a valid state core handles the request.)
	 */
	public static function callback_without_state(): void {
		global $wp_query;
		if ( ! isset( $wp_query->query_vars['paywall-btcpay-settings-callback'] ) ) {
			return;
		}
		$state = isset( $_GET['state'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-time state is the check, made by core.
		if ( '' !== $state && false !== get_transient( BTCPayAuthorizer::state_key( $state ) ) ) {
			return; // core's handler takes it
		}
		wp_safe_redirect( admin_url( 'admin.php?page=coinsnap_paywall' ) );
		exit;
	}

	/** Core's settings registration (sanitize: empty key keeps the stored one, a BTCPay key is checked with BTCPay). */
	public static function admin_init(): void {
		if ( ! coinsnap_paywall_core_ok() ) {
			return;
		}
		SettingsPage::register_for( coinsnap_paywall_core() );
		self::maybe_connect_webhook_once();
		self::maybe_purge_records();
	}

	/**
	 * Core removes old amount records only inside Registrar::ensure(), which this plugin runs on admin actions only.
	 * So once a day, on an administrator's admin page, the same clean-up (same transient as core's, so it runs at most
	 * once a day either way). Bounded work per run (core: at most 1000 index entries).
	 */
	private static function maybe_purge_records(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key = 'coinsnap_paywall_inv_purged';
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		try {
			\CoinsnapCore\Webhook\InvoiceCheck::purge( coinsnap_paywall_core() );
		} catch ( \Throwable $e ) {
			unset( $e ); // Old records stay until the next day.
		}
	}

	/**
	 * Once after the update, on an administrator's admin page (not AJAX, not admin-post): connect the webhook with
	 * core's Registrar (1.3.3 had none). Never on a visitor's request, and only once (guide 6.15: no registration on
	 * every page view). If it fails, payments keep working through the visitor's status check; the notice says why.
	 */
	private static function maybe_connect_webhook_once(): void {
		global $pagenow;
		if ( wp_doing_ajax() || 'admin-post.php' === $pagenow || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_option( self::WEBHOOK_CHECKED ) || ! Coinsnap_Paywall_Security::is_configured() ) {
			return;
		}
		update_option( self::WEBHOOK_CHECKED, '1', false );
		Registrar::ensure( coinsnap_paywall_core() );
	}

	/** @param string $option Option name. @param mixed $value Saved value. */
	public static function credentials_added( $option, $value ): void {
		self::credentials_changed( [], $value );
	}

	/**
	 * Settings saved by an administrator with other credentials: connect the webhook (not forced: a webhook of ours
	 * that the record names is kept). Core's BTCPay callback connects it itself.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public static function credentials_changed( $old, $new ): void {
		if ( ! current_user_can( 'manage_options' ) || ! coinsnap_paywall_core_ok() || ! is_admin() ) {
			return;
		}
		$old = (array) $old;
		$new = (array) $new;
		foreach ( self::CREDENTIALS as $k ) {
			if ( (string) ( $old[ $k ] ?? '' ) !== (string) ( $new[ $k ] ?? '' ) ) {
				if ( Coinsnap_Paywall_Security::is_configured() ) {
					Registrar::ensure( coinsnap_paywall_core() );
				}
				return;
			}
		}
	}

	/** "Connect webhook" (admin-post): capability and nonce before any API call (6.5). */
	public static function connect_webhook_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'coinsnap-paywall' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'coinsnap_paywall_register_webhook' );
		$ok = false;
		if ( coinsnap_paywall_core_ok() && Coinsnap_Paywall_Security::is_configured() ) {
			// The admin asked now: an earlier refusal's 5-minute wait does not apply. Not forced: a working
			// webhook of ours is kept, with its secret.
			delete_transient( Registrar::backoff_key( coinsnap_paywall_core() ) );
			$ok = ! empty( Registrar::ensure( coinsnap_paywall_core() )['ok'] );
		}
		wp_safe_redirect( add_query_arg( 'coinsnap_paywall_webhook', $ok ? 'ok' : 'failed', admin_url( 'admin.php?page=coinsnap_paywall' ) ) );
		exit;
	}

	/** Core's "Re-register Webhook" button (settings page at log level debug): forced, a new webhook and secret. */
	public static function reregister_webhook(): void {
		$nonce = filter_input( INPUT_POST, 'apiNonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( (string) $nonce, 'coinsnap-ajax-nonce' ) ) {
			wp_die( 'Unauthorized!', '', [ 'response' => 403 ] );
		}
		if ( ! coinsnap_paywall_core_ok() ) {
			wp_send_json_error( __( 'The Coinsnap payment library on this site is too old.', 'coinsnap-paywall' ) );
		}
		$core   = coinsnap_paywall_core();
		$result = Registrar::ensure( $core, true );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( (string) $result['reason'] );
		}
		$record = get_option( $core->webhook_key(), [] );
		wp_send_json_success( [
			'message' => __( 'Webhook registered', 'coinsnap-paywall' ),
			'id'      => (string) ( $record[ Coinsnap_Paywall_Security::provider() ]['id'] ?? '' ),
		] );
	}

	public static function menu(): void {
		// Menu icon, source in assets/images/menu-icon.svg. WordPress recolours a menu icon by rewriting
		// double-quoted fill attributes only, so the outline sits in a mask and the painted rect takes the colour.
		$menu_icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMCIgaGVpZ2h0PSIyMCIgdmlld0JveD0iMCAwIDI0IDI0Ij48bWFzayBpZD0ibSI+PGcgZmlsbD0nbm9uZScgc3Ryb2tlPScjZmZmJyBzdHJva2Utd2lkdGg9JzEuOScgc3Ryb2tlLWxpbmVjYXA9J3JvdW5kJyBzdHJva2UtbGluZWpvaW49J3JvdW5kJz48cmVjdCB4PSI1IiB5PSIxMCIgd2lkdGg9IjE0IiBoZWlnaHQ9IjExIiByeD0iMiIvPjxwYXRoIGQ9Ik04IDEwVjdhNCA0IDAgMCAxIDggMHYzTTEyIDE0djMiLz48L2c+PC9tYXNrPjxyZWN0IHdpZHRoPSIyNCIgaGVpZ2h0PSIyNCIgZmlsbD0iI2E3YWFhZCIgbWFzaz0idXJsKCNtKSIvPjwvc3ZnPg==';
		add_menu_page( 'Coinsnap Paywall', 'Coinsnap Paywall', 'manage_options', 'coinsnap_paywall', [ __CLASS__, 'settings_page' ], $menu_icon, 100.01 ); // One block for all Coinsnap plugins: Paywall .01, Donation .02, Invoice Form .03, Crowdfunding .04, Booking Form .05, Pay-per-comment .06, Voting .07.
		add_submenu_page( 'coinsnap_paywall', __( 'Settings', 'coinsnap-paywall' ), __( 'Settings', 'coinsnap-paywall' ), 'manage_options', 'coinsnap_paywall', [ __CLASS__, 'settings_page' ] );
		add_submenu_page( 'coinsnap_paywall', __( 'Paywall Shortcodes', 'coinsnap-paywall' ), __( 'Paywall Shortcodes', 'coinsnap-paywall' ), 'manage_options', 'edit.php?post_type=paywall-shortcode' );
		add_submenu_page( 'coinsnap_paywall', __( 'Transactions', 'coinsnap-paywall' ), __( 'Transactions', 'coinsnap-paywall' ), 'manage_options', 'coinsnap_paywall-transactions', [ __CLASS__, 'transactions_page' ] );
		add_submenu_page( 'coinsnap_paywall', __( 'Logs', 'coinsnap-paywall' ), __( 'Logs', 'coinsnap-paywall' ), 'manage_options', 'coinsnap_paywall-logs', [ __CLASS__, 'logs_page' ] );
		// Where core sends the admin after BTCPay's key page (admin.php?page=coinsnap_paywall-settings): the same settings
		// screen, registered under options.php so it is reachable but not shown in the menu.
		add_submenu_page( 'options.php', __( 'Settings', 'coinsnap-paywall' ), __( 'Settings', 'coinsnap-paywall' ), 'manage_options', 'coinsnap_paywall-settings', [ __CLASS__, 'settings_page' ] );
	}

	public static function settings_page(): void {
		if ( self::core_unavailable() ) {
			return;
		}
		// Each paywall has its own theme (_coinsnap_paywall_theme): core's global theme select has no use here.
		echo '<style>.csc-settings-page .csc-field-row:has(select[name="coinsnap_paywall_options[theme]"]){display:none}</style>';
		SettingsPage::render_page_for( coinsnap_paywall_core() );
	}

	public static function transactions_page(): void {
		if ( self::core_unavailable() ) {
			return;
		}
		TransactionsPage::render_page_for( coinsnap_paywall_core() );
	}

	public static function logs_page(): void {
		if ( self::core_unavailable() ) {
			return;
		}
		LogsPage::render_page_for( coinsnap_paywall_core(), coinsnap_paywall_logger() );
	}

	/** With a core copy that cannot take payments, its screens are not shown (core 1.0.0 printed the keys). */
	private static function core_unavailable(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'coinsnap-paywall' ), 403 );
		}
		if ( coinsnap_paywall_core_ok() ) {
			return false;
		}
		echo '<div class="wrap"><h1>Coinsnap Bitcoin Paywall</h1><p>'
			. esc_html__( 'This page needs a newer Coinsnap payment library than the one running on this site. See the notice above.', 'coinsnap-paywall' )
			. '</p></div>';
		return true;
	}

	/** The plugin's pages and the paywall screens. */
	private static function on_plugin_screen(): bool {
		$page = (string) filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( in_array( $page, self::PAGES, true ) ) {
			return true;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'paywall-shortcode' === $screen->post_type;
	}

	public static function notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! coinsnap_paywall_core_ok() ) {
			$running = function_exists( 'coinsnap_core_active' ) ? (string) coinsnap_core_active()['version'] : '';
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf(
				/* translators: %s: version of the Coinsnap payment library that runs on the site */
				__( 'Coinsnap Bitcoin Paywall takes no payments: the Coinsnap payment library running on this site (version %s) is too old. Another Coinsnap plugin loaded it first; update that plugin (see the notice naming it) or deactivate it. Content stays locked; access already paid for stays.', 'coinsnap-paywall' ),
				'' !== $running ? $running : '?'
			) ) . '</p></div>';
			return;
		}
		if ( ! self::on_plugin_screen() ) {
			return;
		}
		$core = coinsnap_paywall_core();
		SettingsPage::maybe_show_setup_notice( $core );

		$result = (string) filter_input( INPUT_GET, 'coinsnap_paywall_webhook', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( 'ok' === $result || 'failed' === $result ) {
			echo '<div class="notice notice-' . ( 'ok' === $result ? 'success' : 'error' ) . ' is-dismissible"><p>' . esc_html( 'ok' === $result
				? __( 'Coinsnap Bitcoin Paywall: webhook connected.', 'coinsnap-paywall' )
				: __( 'Coinsnap Bitcoin Paywall: the webhook could not be connected.', 'coinsnap-paywall' ) ) . '</p></div>';
		}

		// No API call here: only what the last connection attempt left.
		if ( Coinsnap_Paywall_Security::is_configured() && ! Registrar::is_connected( $core ) ) {
			$reason  = Registrar::last_error( $core );
			$backoff = get_transient( Registrar::backoff_key( $core ) );
			if ( '' !== $reason && is_array( $backoff ) && (int) ( $backoff['status'] ?? 0 ) > 0 ) {
				$reason .= ' (HTTP ' . (int) $backoff['status'] . ')';
			}
			$url    = wp_nonce_url( admin_url( 'admin-post.php?action=coinsnap_paywall_register_webhook' ), 'coinsnap_paywall_register_webhook' );
			$hint   = 'btcpay' === Coinsnap_Paywall_Security::provider()
				? __( 'Payments still work. To also unlock content when the buyer closes the page early, reconnect BTCPay Server with the "Generate API Key" button (the key needs the webhook permission), or connect the webhook below.', 'coinsnap-paywall' )
				: __( 'Payments still work. To also unlock content when the buyer closes the page early, connect the webhook.', 'coinsnap-paywall' );
			printf(
				'<div class="notice notice-warning"><p>%s%s</p><p>%s <a class="button" href="%s">%s</a></p></div>',
				esc_html__( 'Coinsnap Bitcoin Paywall: the webhook is not connected.', 'coinsnap-paywall' ),
				'' === $reason ? '' : ' ' . esc_html( sprintf(
					/* translators: %s: reason given by the payment provider */
					__( 'The payment provider answered: %s', 'coinsnap-paywall' ),
					$reason
				) ),
				esc_html( $hint ),
				esc_url( $url ),
				esc_html__( 'Connect webhook', 'coinsnap-paywall' )
			);
		}
	}

	/**
	 * Core's style and script (from the running core copy) on the plugin's pages; the plugin's own on the paywall
	 * screens (price step per currency, connection status in the meta box).
	 */
	public static function enqueue( $hook ): void {
		$page = (string) filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( in_array( $page, self::PAGES, true ) ) {
			if ( ! coinsnap_paywall_core_ok() ) {
				return;
			}
			$active = coinsnap_core_active();
			wp_enqueue_style( 'coinsnap-core-admin', $active['url'] . 'assets/css/admin.css', [], $active['version'] );
			wp_enqueue_script( 'coinsnap-core-admin', $active['url'] . 'assets/js/admin.js', [ 'jquery' ], $active['version'], true );
			wp_localize_script( 'coinsnap-core-admin', 'CoinsnapCoreAdmin', [
				'ajax_url'          => admin_url( 'admin-ajax.php' ),
				'nonce'             => wp_create_nonce( 'coinsnap-ajax-nonce' ),
				'option_key'        => Coinsnap_Paywall_Security::OPTIONS,
				'connection_action' => 'coinsnap_paywall_connection_handler',
				'btcpay_action'     => 'coinsnap_paywall_btcpay_apiurl_handler',
				'webhook_action'    => 'coinsnap_paywall_reregister_webhook',
				'post'              => 0,
			] );
		}
	}

	/**
	 * Paywalls as sources on core's transactions page (only for this plugin's instance).
	 *
	 * @param array $sources  Sources so far.
	 * @param mixed $instance Core's plugin instance the page is for.
	 * @return array
	 */
	public static function transaction_sources( $sources, $instance = null ) {
		if ( ! $instance instanceof \CoinsnapCore\PluginInstance || Coinsnap_Paywall_Security::OPTIONS !== $instance->option_key() ) {
			return $sources;
		}
		$sources = is_array( $sources ) ? $sources : [];
		foreach ( get_posts( [ 'post_type' => 'paywall-shortcode', 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ] ) as $paywall ) {
			$sources[] = [ 'id' => (int) $paywall->ID, 'title' => '' !== $paywall->post_title ? $paywall->post_title : '#' . $paywall->ID ];
		}
		return $sources;
	}

	/**
	 * A paywall's title as the source label on core's transactions page (only for this plugin's instance).
	 *
	 * @param string $label     Label so far.
	 * @param mixed  $source_id Paywall ID.
	 * @param mixed  $instance  Core's plugin instance the page is for.
	 * @return string
	 */
	public static function transaction_source_label( $label, $source_id, $instance = null ) {
		if ( ! $instance instanceof \CoinsnapCore\PluginInstance || Coinsnap_Paywall_Security::OPTIONS !== $instance->option_key() ) {
			return $label;
		}
		$paywall = get_post( (int) $source_id );
		return ( $paywall && 'paywall-shortcode' === $paywall->post_type && '' !== $paywall->post_title ) ? $paywall->post_title : $label;
	}

	/**
	 * BTCPay "Generate API key" (admin AJAX): core's handler checks the nonce and the capability, issues the one-time
	 * state and builds the authorize URL; the server URL is saved by the callback together with a key BTCPay confirmed.
	 */
	public static function btcpay_url_handler(): void {
		if ( ! coinsnap_paywall_core_ok() ) {
			wp_send_json_error( 'Error processing request.' );
		}
		AjaxHandlers::handle_btcpay_url( coinsnap_paywall_core() );
	}
}
