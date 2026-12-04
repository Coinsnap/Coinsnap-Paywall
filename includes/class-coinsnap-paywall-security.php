<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Util\ProviderFactory;

/**
 * Server-side payment and access security for Coinsnap Bitcoin Paywall.
 *
 * Follows the Coinsnap Plugin Security Guide:
 * - the price, currency and duration of an invoice come from the paywall saved on the server;
 * - access is granted only after the Coinsnap or BTCPay API confirms the invoice the plugin
 *   created and stored itself, never because the browser (or a webhook body) says so;
 * - the browser holds only a random, unguessable access token (stored hashed);
 * - each invoice grants access once, to the visitor whose token started it.
 *
 * Talking to Coinsnap and BTCPay Server goes through coinsnap-core (coinsnap_paywall_core()): the invoice is
 * created by core's provider, which also records its amount; "is it paid" comes from core's check_invoice_status()
 * (Settled, not marked paid by hand, created by this plugin, amount and currency as recorded). On top of that
 * the plugin keeps its own checks: the invoice's metadata.paywallId and metadata.postId must be this row's, the
 * amount and currency must equal this row's, and only a pending row of this plugin's table becomes paid, once.
 * That row, tied to the visitor's token, is what grants access.
 */
class Coinsnap_Paywall_Security {

	const OPTIONS       = 'coinsnap_paywall_options';
	// 3 was 1.3.3 (1.3.2 saved 2 for its own table). 4: coinsnap-core (settings renamed, core's payment table,
	// amount records of open invoices), see Coinsnap_Paywall_Upgrade.
	const DB_VERSION    = '4';
	const DB_OPTION     = 'coinsnap_paywall_db_version';
	const UPGRADED_AT   = 'coinsnap_paywall_security_upgraded_at';
	const TOKEN_COOKIE  = 'coinsnap_paywall_token';
	const LEGACY_COOKIE = 'coinsnap_initiated_';
	const LEGACY_WINDOW = DAY_IN_SECONDS;
	const INVOICE_TYPE  = 'Coinsnap Bitcoin Paywall';

	/* ---------------------------------------------------------------------
	 * Database
	 * ------------------------------------------------------------------- */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'coinsnap_paywall_invoices';
	}

	/** Core's payment table of this plugin (transactions page, "created by this plugin" check). */
	public static function core_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'coinsnap_paywall_payments';
	}

	/**
	 * One row per invoice the plugin created. invoice_id is the primary key, so an invoice is acted on once.
	 * Called on activation: no coinsnap-core call here (activation may run on another plugin's older core copy).
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
  invoice_id varchar(64) NOT NULL,
  paywall_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  token_hash char(64) NOT NULL,
  provider varchar(16) NOT NULL,
  amount varchar(32) NOT NULL,
  currency varchar(8) NOT NULL,
  duration_hours int(10) unsigned NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'pending',
  created_at datetime NOT NULL,
  paid_at datetime DEFAULT NULL,
  access_expires datetime DEFAULT NULL,
  PRIMARY KEY  (invoice_id),
  KEY token_post (token_hash,post_id)
) {$charset};" );
		if ( ! get_option( self::UPGRADED_AT ) ) {
			update_option( self::UPGRADED_AT, time(), false );
		}
	}

	/**
	 * On every request (plugins_loaded): bring the database to this version. Plugin updates don't run the
	 * activation hook. The own table is created once (version 3); the coinsnap-core part (Coinsnap_Paywall_Upgrade)
	 * runs only with a usable core, does its one-time steps once and then writes amount records in batches, and sets
	 * version 4 when it is done.
	 */
	public static function maybe_install(): void {
		$version = (string) get_option( self::DB_OPTION, '' );
		if ( $version === self::DB_VERSION ) {
			return;
		}
		// The plugin's own table, once per version (also while another plugin's old core runs): version 3.
		if ( '' === $version || version_compare( $version, '3', '<' ) ) {
			self::install();
			update_option( self::DB_OPTION, '3' );
		}
		// The coinsnap-core part, only with a usable core; it remembers how far it got (Coinsnap_Paywall_Upgrade).
		if ( coinsnap_paywall_core_ok() && Coinsnap_Paywall_Upgrade::run() ) {
			update_option( self::DB_OPTION, self::DB_VERSION );
		}
	}

	/* ---------------------------------------------------------------------
	 * Configuration (core's settings)
	 * ------------------------------------------------------------------- */

	/** 'coinsnap' or 'btcpay', as chosen in the settings. */
	public static function provider(): string {
		$s = SettingsPage::get_settings_for( coinsnap_paywall_core() );
		return 'btcpay' === ( $s['payment_provider'] ?? '' ) ? 'btcpay' : 'coinsnap';
	}

	public static function is_configured(): bool {
		return SettingsPage::is_configured( coinsnap_paywall_core() );
	}

	/**
	 * The payment server's own reason for refusing a call (the "message" of its error reply), as plain
	 * text of at most 200 characters; '' when there is none. For the log and for wp-admin only.
	 */
	public static function api_reason( $body ): string {
		if ( ! is_array( $body ) ) {
			return '';
		}
		$reason = $body['message'] ?? ( $body['errors'][0]['message'] ?? ( $body['error'] ?? ( $body[0]['message'] ?? '' ) ) );
		if ( ! is_string( $reason ) ) {
			return '';
		}
		$reason = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $reason ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $reason, 0, 200 ) : substr( $reason, 0, 200 );
	}

	/* ---------------------------------------------------------------------
	 * Paywalls: price, currency and duration come from the server only
	 * ------------------------------------------------------------------- */

	/**
	 * The paywall that protects a post: the first [paywall_payment id="..."] in its content,
	 * the same one restrict_page_content() cuts the content at.
	 * Returns null if the post isn't public or has no valid paywall.
	 */
	public static function paywall_for_post( int $postId ): ?array {
		$post = $postId > 0 ? get_post( $postId ) : null;
		if ( ! $post || ! is_post_publicly_viewable( $post ) || post_password_required( $post ) ) {
			return null;
		}
		if ( ! preg_match( '/' . get_shortcode_regex( [ 'paywall_payment' ] ) . '/', (string) $post->post_content, $m ) ) {
			return null;
		}
		$atts      = shortcode_parse_atts( $m[3] ?? '' );
		$paywallId = is_array( $atts ) ? absint( $atts['id'] ?? 0 ) : 0;
		$paywall   = $paywallId > 0 ? get_post( $paywallId ) : null;
		if ( ! $paywall || $paywall->post_type !== 'paywall-shortcode' || $paywall->post_status !== 'publish' ) {
			return null;
		}
		$currency = (string) get_post_meta( $paywallId, '_coinsnap_paywall_currency', true );
		$currency = $currency !== '' ? $currency : 'SATS';
		$price    = self::normalize_amount( get_post_meta( $paywallId, '_coinsnap_paywall_price', true ), $currency );
		$duration = (int) get_post_meta( $paywallId, '_coinsnap_paywall_duration', true );
		if ( $price === null || ! in_array( $currency, COINSNAP_CURRENCIES, true ) ) {
			return null;
		}
		return [
			'paywall_id' => $paywallId,
			'post_id'    => (int) $post->ID,
			'price'      => $price,
			'currency'   => $currency,
			'duration'   => $duration > 0 ? $duration : 24,
		];
	}

	/** Number of decimal places compared for a currency. */
	public static function scale( string $currency ): int {
		$c = strtoupper( $currency );
		if ( $c === 'BTC' ) {
			return 8;
		}
		return in_array( $c, [ 'SATS', 'JPY' ], true ) ? 0 : 2;
	}

	/**
	 * A positive amount as a fixed-point string for the currency, or null.
	 * A price of 0, a negative or a non-numeric amount is never payable.
	 */
	public static function normalize_amount( $value, string $currency ): ?string {
		if ( ! is_int( $value ) && ! is_float( $value ) && ! is_string( $value ) ) {
			return null;
		}
		$s = trim( (string) $value );
		// Plain decimals, or the exponent form PHP uses when a small float is saved as post meta (1.0E-5).
		if ( ! preg_match( '/^\d+(?:\.\d+)?(?:[eE]-?\d+)?$/', $s ) ) {
			return null;
		}
		$f = (float) $s;
		if ( ! is_finite( $f ) || $f <= 0 || $f > 1e12 ) {
			return null;
		}
		$n = number_format( $f, self::scale( $currency ), '.', '' );
		return ( (float) $n > 0 ) ? $n : null;
	}

	/** The amount in the currency's smallest compared unit, as an integer. */
	public static function to_units( $value, string $currency ): ?int {
		$n = self::normalize_amount( $value, $currency );
		if ( $n === null ) {
			return null;
		}
		return (int) str_replace( '.', '', $n );
	}

	/**
	 * What the invoice is created for, from the paywall's price: the integer coinsnap-core's create_invoice() takes
	 * (whole sats for SATS, the amount x 100 for every other currency), the invoice currency, and the amount as the
	 * plugin records it in its row. Core has no fractional BTC, so a BTC price becomes the same amount in SATS
	 * (x 100 000 000; the paywall's 8 decimals make it a whole number). Null when the price is not payable.
	 *
	 * @return array{core:int, currency:string, amount:string}|null
	 */
	public static function invoice_amount( string $price, string $currency ): ?array {
		$c     = strtoupper( $currency );
		$units = self::to_units( $price, $c );
		if ( $units === null || $units <= 0 ) {
			return null;
		}
		if ( $c === 'BTC' ) {
			return [ 'core' => $units, 'currency' => 'SATS', 'amount' => (string) $units ];
		}
		if ( $c === 'SATS' ) {
			return [ 'core' => $units, 'currency' => 'SATS', 'amount' => (string) self::normalize_amount( $price, 'SATS' ) ];
		}
		// Core divides by 100: cents for 2-decimal currencies, the whole amount x 100 for JPY.
		return [ 'core' => $units * ( 10 ** ( 2 - self::scale( $c ) ) ), 'currency' => $c, 'amount' => (string) self::normalize_amount( $price, $c ) ];
	}

	/**
	 * The plugin's own check of the API's invoice against its row: Settled, not marked paid by hand on BTCPay,
	 * the row's currency, and the row's amount (1 unit of the currency's compared scale for rounding).
	 * The amount is read where coinsnap-core reads it: Coinsnap invoiceAmount (fallback fiatAmount, both in the
	 * invoice currency), BTCPay amount.
	 */
	public static function invoice_pays( array $invoice, string $expectedAmount, string $currency, bool $isBtcpay ): bool {
		$expected = self::to_units( $expectedAmount, $currency );
		if ( $expected === null || $expected <= 0 || ( $invoice['status'] ?? '' ) !== 'Settled' ) {
			return false;
		}
		if ( $isBtcpay && ( $invoice['additionalStatus'] ?? '' ) === 'Marked' ) {
			return false;
		}
		if ( strtoupper( (string) ( $invoice['currency'] ?? '' ) ) !== strtoupper( $currency ) ) {
			return false;
		}
		if ( ! $isBtcpay && 'SATS' === strtoupper( $currency ) ) {
			// Coinsnap SATS invoice: `amount` is the amount in sats (what 1.3.3 read) and `invoiceAmount` the amount in
			// the invoice currency, i.e. also sats. Either one equal to the recorded sats, exactly, is accepted, so this
			// check is never stricter than 1.3.3 on which field holds the sats. (Core's own check must pass as well.)
			foreach ( [ 'invoiceAmount', 'amount' ] as $field ) {
				$v = $invoice[ $field ] ?? null;
				if ( ( is_int( $v ) || is_float( $v ) || ( is_string( $v ) && is_numeric( $v ) ) ) && (float) $v === (float) $expected ) {
					return true;
				}
			}
			return false;
		}
		$value = $isBtcpay ? ( $invoice['amount'] ?? '' ) : ( $invoice['invoiceAmount'] ?? ( $invoice['fiatAmount'] ?? '' ) );
		if ( is_float( $value ) ) {
			$value = number_format( $value, self::scale( $currency ), '.', '' );
		}
		$paid = self::to_units( $value, $currency );
		return $paid !== null && abs( $paid - $expected ) <= 1;
	}

	/* ---------------------------------------------------------------------
	 * Visitor access token: random, unguessable, stored only as a hash
	 * ------------------------------------------------------------------- */

	public static function read_token(): string {
		$t = isset( $_COOKIE[ self::TOKEN_COOKIE ] ) ? (string) wp_unslash( $_COOKIE[ self::TOKEN_COOKIE ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return preg_match( '/^[a-f0-9]{64}$/', $t ) ? $t : '';
	}

	public static function token_hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	/** Reuse the visitor's token or create one, and (re)send the cookie for at least $seconds. */
	public static function ensure_token( int $seconds ): string {
		$token = self::read_token();
		if ( $token === '' ) {
			$token = bin2hex( random_bytes( 32 ) );
		}
		if ( ! headers_sent() ) {
			setcookie( self::TOKEN_COOKIE, $token, [
				'expires'  => time() + max( 30 * DAY_IN_SECONDS, $seconds ),
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			] );
		}
		$_COOKIE[ self::TOKEN_COOKIE ] = $token;
		return $token;
	}

	/** Access comes only from a paid row the server recorded for this visitor's token and this post. */
	public static function has_access( int $postId ): bool {
		$token = self::read_token();
		if ( $token === '' || $postId <= 0 ) {
			return false;
		}
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare(
			'SELECT 1 FROM %i WHERE token_hash = %s AND post_id = %d AND status = %s AND access_expires > %s LIMIT 1',
			self::table(), self::token_hash( $token ), $postId, 'paid', current_time( 'mysql', true )
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $found !== null;
	}

	/* ---------------------------------------------------------------------
	 * Starting a payment
	 * ------------------------------------------------------------------- */

	/**
	 * Create an invoice for the paywall of $postId from server-side data only and record it.
	 * Returns the checkout link, or null. With a coinsnap-core copy that cannot take payments nothing is sent.
	 */
	public static function start_payment( int $postId ): ?string {
		if ( ! coinsnap_paywall_core_ok() ) {
			return null;
		}
		$paywall = self::paywall_for_post( $postId );
		if ( $paywall === null || ! self::is_configured() ) {
			return null;
		}
		$sum = self::invoice_amount( $paywall['price'], $paywall['currency'] );
		if ( $sum === null ) {
			return null;
		}
		$provider = self::provider();
		$orderId  = 'paywall-' . $paywall['paywall_id'] . '-' . $paywall['post_id'] . '-' . bin2hex( random_bytes( 6 ) );
		$standard = self::standard_metadata( $paywall, $paywall['price'] );
		// type, orderId, paywallId and postId are what a payment is matched by (confirm_invoice()); the rest is for
		// the merchant, under the standard BTCPay/Coinsnap names. Visitors are anonymous: no personal data. Core's own
		// form_id and orderNumber are not sent (null is dropped by core), so the metadata is what 1.3.3 sent.
		$metadata = self::without_empty( [
			'type'      => self::INVOICE_TYPE,
			'orderId'   => $orderId,
			'paywallId' => (string) $paywall['paywall_id'],
			'postId'    => (string) $paywall['post_id'],
		] + $standard ) + [ 'form_id' => null, 'orderNumber' => null ];

		// The server's answer to the create call, for the log when it refuses (core keeps only Coinsnap's).
		$last    = null;
		$capture = function ( $res ) use ( &$last ) {
			$last = $res;
		};
		add_action( 'wpbn_coinsnap_response', $capture );
		add_action( 'wpbn_btcpay_response', $capture );
		try {
			$inv = ProviderFactory::create( coinsnap_paywall_core(), $provider )->create_invoice(
				(int) $paywall['paywall_id'],
				$sum['core'],
				$sum['currency'],
				[
					'order_id'               => $orderId,
					'redirect_url'           => (string) get_permalink( $paywall['post_id'] ),
					'redirect_automatically' => true,
					'metadata'               => $metadata,
				]
			);
		} catch ( \Throwable $e ) {
			$inv = [];
		}
		remove_action( 'wpbn_coinsnap_response', $capture );
		remove_action( 'wpbn_btcpay_response', $capture );

		if ( ! is_string( $inv['invoice_id'] ?? null ) || '' === $inv['invoice_id'] || ! is_string( $inv['payment_url'] ?? null ) || '' === $inv['payment_url'] ) {
			// Why the server refused it (status and its message), so the admin can find the cause in the log.
			if ( 'invoice_refused' === ( $inv['error'] ?? '' ) ) {
				$code = (int) ( $inv['status'] ?? 0 );
				$why  = self::api_reason( [ 'message' => (string) ( $inv['message'] ?? '' ) ] );
			} else {
				$code = ( is_array( $last ) && ! is_wp_error( $last ) ) ? (int) wp_remote_retrieve_response_code( $last ) : 0;
				$why  = ( is_array( $last ) && ! is_wp_error( $last ) ) ? self::api_reason( json_decode( (string) wp_remote_retrieve_body( $last ), true ) ) : '';
			}
			self::log( 'error', 'invoice create failed status=' . $code . ( $why !== '' ? ' message=' . $why : '' ) );
			return null;
		}
		$invoiceId = substr( $inv['invoice_id'], 0, 64 );

		$token = self::ensure_token( $paywall['duration'] * HOUR_IN_SECONDS + DAY_IN_SECONDS );
		global $wpdb;
		$now = current_time( 'mysql', true );
		$ok  = $wpdb->insert( self::table(), [
			'invoice_id'     => $invoiceId,
			'paywall_id'     => $paywall['paywall_id'],
			'post_id'        => $paywall['post_id'],
			'token_hash'     => self::token_hash( $token ),
			'provider'       => $provider,
			'amount'         => $sum['amount'],
			'currency'       => $sum['currency'],
			'duration_hours' => $paywall['duration'],
			'status'         => 'pending',
			'created_at'     => $now,
		] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Core's row: the transactions page, and core's "created by this plugin" check of the invoice.
		$core_ok = $wpdb->insert( self::core_table(), [
			'source_id'          => $paywall['paywall_id'],
			'transaction_id'     => $orderId,
			'customer_name'      => '',
			'customer_email'     => '',
			'amount'             => (float) $sum['amount'],
			'currency'           => $sum['currency'],
			'description'        => (string) $standard['itemDesc'],
			'payment_provider'   => $provider,
			'payment_invoice_id' => $invoiceId,
			'payment_status'     => 'unpaid',
			'payment_url'        => $inv['payment_url'],
			'created_at'         => $now,
			'updated_at'         => $now,
		] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $ok === false || $core_ok === false ) {
			self::log( 'error', 'invoice record failed', $invoiceId );
			return null;
		}
		return $inv['payment_url'];
	}

	/** What the unlock is for, as invoice metadata. Plain values; empty ones are left out. */
	private static function standard_metadata( array $paywall, string $amount ): array {
		$postTitle    = trim( (string) get_post_field( 'post_title', $paywall['post_id'], 'raw' ) );
		$paywallTitle = trim( (string) get_post_field( 'post_title', $paywall['paywall_id'], 'raw' ) );
		$itemDesc     = $postTitle !== '' ? sprintf( 'Access to: %s', $postTitle ) : 'Paywall access';
		$itemCode     = 'paywall-' . $paywall['paywall_id'];
		return [
			'itemDesc'      => $itemDesc,
			'itemCode'      => $itemCode,
			'lineItems'     => [ [
				'name'     => $itemDesc,
				'sku'      => $itemCode,
				'quantity' => 1,
				'price'    => $amount,
				'total'    => $amount,
				'currency' => $paywall['currency'],
			] ],
			'postTitle'     => $postTitle,
			'paywallTitle'  => $paywallTitle,
			'pageUrl'       => (string) get_permalink( $paywall['post_id'] ),
			'durationHours' => (int) $paywall['duration'],
			'platform'      => 'wordpress',
			'plugin'        => 'coinsnap-paywall',
			'pluginVersion' => COINSNAP_PAYWALL_VERSION,
			'language'      => (string) get_locale(),
		];
	}

	/** Metadata without '' / null / empty arrays (also nested); a list stays a list. */
	public static function without_empty( array $data ): array {
		$isList = $data === [] || array_keys( $data ) === range( 0, count( $data ) - 1 );
		$out    = [];
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = self::without_empty( $value );
				if ( $value === [] ) {
					continue;
				}
			} elseif ( $value === null || ( is_string( $value ) && trim( $value ) === '' ) || is_object( $value ) ) {
				continue;
			}
			$out[ $key ] = $value;
		}
		return $isList ? array_values( $out ) : $out;
	}

	/* ---------------------------------------------------------------------
	 * Confirming a payment: ask the API about invoices the server stored
	 * ------------------------------------------------------------------- */

	/**
	 * Check the visitor's own pending invoices for this post with the API.
	 * Returns ['paid' => bool, 'pending' => bool]. The browser only learns the result.
	 */
	public static function refresh_access( int $postId ): array {
		if ( self::has_access( $postId ) ) {
			return [ 'paid' => true, 'pending' => false ];
		}
		$pending = self::claim_legacy_invoice( $postId );
		if ( self::has_access( $postId ) ) {
			return [ 'paid' => true, 'pending' => false ];
		}
		$token = self::read_token();
		if ( $token === '' ) {
			return [ 'paid' => false, 'pending' => $pending ];
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM %i WHERE token_hash = %s AND post_id = %d AND status = %s AND created_at > %s ORDER BY created_at DESC LIMIT 3',
			self::table(), self::token_hash( $token ), $postId, 'pending', gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS )
		), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		foreach ( (array) $rows as $row ) {
			$result = self::confirm_invoice( $row );
			if ( $result === 'paid' ) {
				return [ 'paid' => true, 'pending' => false ];
			}
			$pending = $pending || $result === 'pending' || $result === 'retry';
		}
		return [ 'paid' => false, 'pending' => $pending ];
	}

	/**
	 * Ask the API about one of the plugin's pending rows and act on the answer. The one path for the visitor's
	 * status check and the webhook: the same checks, and the row is marked paid once.
	 *
	 * @param array $row A row of the plugin's table.
	 * @return string paid | pending (not paid yet) | retry (the API could not be asked) | closed (never payable)
	 */
	public static function confirm_invoice( array $row ): string {
		if ( ! coinsnap_paywall_core_ok() ) {
			return 'pending';
		}
		$invoiceId = (string) $row['invoice_id'];
		if ( self::provider() !== $row['provider'] || ! self::is_configured() ) {
			return 'pending';
		}
		try {
			$status = ProviderFactory::create( coinsnap_paywall_core(), (string) $row['provider'] )->check_invoice_status( $invoiceId );
		} catch ( \Throwable $e ) {
			$status = [ 'retry' => true ];
		}
		if ( ! empty( $status['retry'] ) ) {
			self::log( 'warning', 'retry: API unavailable', $invoiceId );
			return 'retry';
		}
		$invoice = is_array( $status['metadata'] ?? null ) ? $status['metadata'] : [];
		if ( 'error' === ( $status['status'] ?? '' ) ) {
			self::log( 'info', 'unknown invoice', $invoiceId );
			self::set_status( $invoiceId, 'invalid' );
			return 'closed';
		}
		$meta = is_array( $invoice['metadata'] ?? null ) ? $invoice['metadata'] : [];
		if ( (string) ( $meta['paywallId'] ?? '' ) !== (string) $row['paywall_id'] || (string) ( $meta['postId'] ?? '' ) !== (string) $row['post_id'] ) {
			self::log( 'security', 'not ours', $invoiceId );
			self::set_status( $invoiceId, 'invalid' );
			return 'closed';
		}
		// Core: Settled, not Marked, created here, amount and currency as recorded at creation. Plugin: the same
		// against its own row. Both must say paid.
		$pays = self::invoice_pays( $invoice, (string) $row['amount'], (string) $row['currency'], $row['provider'] === 'btcpay' );
		if ( ! empty( $status['paid'] ) && $pays ) {
			self::mark_paid_once( $invoiceId, (int) $row['duration_hours'] );
			return 'paid';
		}
		if ( $pays ) {
			// Paid in full by the plugin's own check, but core says no: its amount record or payment row is missing
			// (e.g. an update still writing records), or core reads another amount field. Not granted, and not closed
			// for good either: the row stays pending and is asked again; the admin sees why in the log.
			self::log( 'error', 'paid per the plugin, refused by core (amount record or payment row missing, or another amount field): left pending', $invoiceId );
			return 'pending';
		}
		$state = (string) ( $invoice['status'] ?? '' );
		if ( $state === 'Settled' ) {
			self::log( 'security', 'amount mismatch', $invoiceId );
			self::set_status( $invoiceId, 'invalid' );
			return 'closed';
		}
		if ( in_array( $state, [ 'Expired', 'Invalid' ], true ) ) {
			self::log( 'info', 'status ' . strtolower( $state ), $invoiceId );
			self::set_status( $invoiceId, 'expired' );
			return 'closed';
		}
		return 'pending'; // New, Processing or unknown: not paid yet
	}

	/**
	 * Only a pending row becomes paid; the WHERE clause makes it happen once. Core's row follows (for the
	 * transactions page) through core's own once-only update.
	 */
	private static function mark_paid_once( string $invoiceId, int $durationHours ): bool {
		global $wpdb;
		$now     = time();
		$updated = $wpdb->query( $wpdb->prepare(
			'UPDATE %i SET status = %s, paid_at = %s, access_expires = %s WHERE invoice_id = %s AND status = %s',
			self::table(), 'paid', gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + max( 1, $durationHours ) * HOUR_IN_SECONDS ), $invoiceId, 'pending'
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $updated === 1 ) {
			PaymentTable::mark_paid_once( coinsnap_paywall_core(), $invoiceId );
			self::log( 'info', 'access granted', $invoiceId );
			return true;
		}
		return false;
	}

	/** Never moves a paid row. Core's unpaid row follows as failed (transactions page). */
	private static function set_status( string $invoiceId, string $status ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'UPDATE %i SET status = %s WHERE invoice_id = %s AND status = %s',
			self::table(), $status, $invoiceId, 'pending'
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare(
			'UPDATE %i SET payment_status = %s, updated_at = %s WHERE payment_invoice_id = %s AND payment_status = %s',
			self::core_table(), 'failed', current_time( 'mysql', true ), $invoiceId, 'unpaid'
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/* ---------------------------------------------------------------------
	 * Invoices started by the old version (guide 6.7)
	 * ------------------------------------------------------------------- */

	/**
	 * The old version kept the invoice ID only in a browser cookie. For one day after the
	 * upgrade, such an invoice is accepted once if the API says it is Settled for the
	 * paywall's current price and currency. The cookie is read as JSON, never unserialized.
	 *
	 * Returns true while that invoice is still open (not paid yet, or the API could not be asked):
	 * the old cookie is then kept, so a visitor who pays a moment later is still recognised.
	 * In every other case the cookie is removed.
	 */
	public static function claim_legacy_invoice( int $postId ): bool {
		$name = self::LEGACY_COOKIE . $postId;
		if ( ! isset( $_COOKIE[ $name ] ) ) {
			return false;
		}
		$raw  = (string) wp_unslash( $_COOKIE[ $name ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$open = self::legacy_invoice_open( $postId, $raw );
		if ( ! $open ) {
			unset( $_COOKIE[ $name ] );
			if ( ! headers_sent() ) {
				setcookie( $name, '', time() - 3600, '/' );
			}
		}
		return $open;
	}

	/** Accepts the old invoice if it is paid. @return bool true = still open, keep the cookie */
	private static function legacy_invoice_open( int $postId, string $raw ): bool {
		$upgradedAt = (int) get_option( self::UPGRADED_AT, 0 );
		if ( $upgradedAt <= 0 || time() > $upgradedAt + self::LEGACY_WINDOW ) {
			return false;
		}
		$data      = json_decode( $raw, true );
		$invoiceId = is_array( $data ) && is_string( $data['invoice_id'] ?? null ) ? $data['invoice_id'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $invoiceId ) ) {
			return false;
		}
		if ( ! coinsnap_paywall_core_ok() ) {
			return true; // Cannot ask now: keep the cookie for a later check.
		}
		$paywall = self::paywall_for_post( $postId );
		if ( $paywall === null || ! self::is_configured() ) {
			return false;
		}
		$isBtcpay = self::provider() === 'btcpay';
		try {
			$status = ProviderFactory::create( coinsnap_paywall_core(), $isBtcpay ? 'btcpay' : 'coinsnap' )->check_invoice_status( $invoiceId );
		} catch ( \Throwable $e ) {
			$status = [ 'retry' => true ];
		}
		if ( ! empty( $status['retry'] ) ) {
			self::log( 'warning', 'retry: API unavailable', $invoiceId );
			return true;
		}
		if ( 'error' === ( $status['status'] ?? '' ) || ! is_array( $status['metadata'] ?? null ) ) {
			return false;
		}
		$invoice = $status['metadata'];
		$meta    = is_array( $invoice['metadata'] ?? null ) ? $invoice['metadata'] : [];
		// Old Coinsnap invoices carry metadata.type; old BTCPay invoices had no metadata.
		if ( ! $isBtcpay && ( $meta['type'] ?? '' ) !== self::INVOICE_TYPE ) {
			return false;
		}
		if ( isset( $meta['paywallId'] ) ) {
			return false; // new-style invoices are handled from their own record
		}
		if ( ! self::invoice_pays( $invoice, $paywall['price'], $paywall['currency'], $isBtcpay ) ) {
			// Not paid yet: ask again on the next check. Anything else (paid for another amount, expired) is final.
			return in_array( (string) ( $invoice['status'] ?? '' ), [ 'New', 'Processing' ], true );
		}
		$token = self::ensure_token( $paywall['duration'] * HOUR_IN_SECONDS + DAY_IN_SECONDS );
		global $wpdb;
		$now = time();
		// The primary key on invoice_id lets one invoice be claimed once, by one visitor.
		$wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO %i (invoice_id, paywall_id, post_id, token_hash, provider, amount, currency, duration_hours, status, created_at, paid_at, access_expires) VALUES (%s, %d, %d, %s, %s, %s, %s, %d, %s, %s, %s, %s)',
			self::table(), $invoiceId, $paywall['paywall_id'], $paywall['post_id'], self::token_hash( $token ), $isBtcpay ? 'btcpay' : 'coinsnap',
			$paywall['price'], $paywall['currency'], $paywall['duration'], 'paid',
			gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + $paywall['duration'] * HOUR_IN_SECONDS )
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( (int) $wpdb->rows_affected === 1 ) {
			self::log( 'info', 'legacy invoice accepted', $invoiceId );
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Logs: a fixed reason and the invoice ID, nothing else (5, 6.13)
	 * ------------------------------------------------------------------- */

	/**
	 * Write to the plugin's log (core's logger, wp-content/uploads/paywall-logs; the Logs page shows it).
	 * security and error lines are always written; warning and info follow the log level in the settings.
	 * SECURITY lines: at most 10 a minute.
	 */
	public static function log( string $level, string $reason, string $invoiceId = '' ): void {
		if ( $level === 'security' && ! self::security_log_allowed() ) {
			return;
		}
		$id   = substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $invoiceId ), 0, 64 );
		$line = sprintf( '[coinsnap-paywall] %s reason=%s invoice=%s', strtoupper( $level ), $reason, $id !== '' ? $id : '-' );
		if ( ! coinsnap_paywall_core_ok() ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( $line );
			return;
		}
		$logger = coinsnap_paywall_logger();
		if ( $level === 'security' || $level === 'error' ) {
			$logger->error( $line );
		} elseif ( $level === 'warning' ) {
			$logger->warning( $line );
		} else {
			$logger->info( $line );
		}
	}

	private static function security_log_allowed(): bool {
		$key   = 'coinsnap_paywall_seclog_' . gmdate( 'YmdHi' );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, 2 * MINUTE_IN_SECONDS );
		if ( $count === 11 ) {
			$line = '[coinsnap-paywall] SECURITY more rejections this minute, not logged';
			if ( coinsnap_paywall_core_ok() ) {
				coinsnap_paywall_logger()->error( $line );
			} else {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( $line );
			}
		}
		return $count <= 10;
	}
}
