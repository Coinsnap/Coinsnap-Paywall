<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Webhook\InvoiceCheck;

/**
 * The update to coinsnap-core (database version 4), run by Coinsnap_Paywall_Security::maybe_install() on
 * plugins_loaded with a usable core, until it reports done. Every step can run again without changing anything.
 *
 *  1. Settings: coinsnap_paywall_options keeps its name; the keys 1.3.3 used for the provider and the BTCPay
 *     server (provider, btcpay_url) get core's names (payment_provider, btcpay_host). Keys, store IDs and every
 *     other key stay as they are. A COINSNAP_SERVER_URL other than Coinsnap's own, defined in wp-config.php,
 *     becomes core's coinsnap_api_base (1.3.3 sent its Coinsnap calls there). The stored connection test result
 *     (coinsnap_paywall_connection_result) is removed: core's settings page checks the connection itself.
 *  2. Core's payment table {prefix}coinsnap_paywall_payments; every row of the plugin's table is copied into it
 *     (status pending -> unpaid, paid -> paid, invalid/expired -> failed). The plugin's table stays the record
 *     of who has access until when; nothing in it changes.
 *  3. Core's amount record for every pending row (500 rows per request), so core checks the amount of an
 *     invoice opened before the update like that of a new one. Without a record core would accept any amount
 *     for a day; the plugin's own check against its row stays in place in any case.
 */
class Coinsnap_Paywall_Upgrade {

	const CURSOR = 'coinsnap_paywall_upgrade_cursor';
	const BATCH  = 500;

	/** @return bool true when every step is done. */
	public static function run(): bool {
		// Steps 1 and 2 once: the cursor option exists from then on ('' = start of step 3) until the end.
		if ( false === get_option( self::CURSOR ) ) {
			self::settings();
			PaymentTable::activate( coinsnap_paywall_core() );
			if ( ! self::copy_rows() ) {
				return false;
			}
			update_option( self::CURSOR, '', false );
		}
		if ( ! self::record_open_invoices() ) {
			return false;
		}
		delete_option( self::CURSOR );
		return true;
	}

	/** Step 1. */
	public static function settings(): void {
		$o = get_option( Coinsnap_Paywall_Security::OPTIONS, null );
		if ( is_array( $o ) ) {
			$changed = false;
			foreach ( [ 'provider' => 'payment_provider', 'btcpay_url' => 'btcpay_host' ] as $old => $new ) {
				if ( array_key_exists( $old, $o ) ) {
					if ( ! array_key_exists( $new, $o ) || '' === (string) $o[ $new ] ) {
						$o[ $new ] = $o[ $old ];
					}
					unset( $o[ $old ] );
					$changed = true;
				}
			}
			if ( isset( $o['payment_provider'] ) && ! in_array( $o['payment_provider'], [ 'coinsnap', 'btcpay' ], true ) ) {
				$o['payment_provider'] = 'coinsnap';
				$changed               = true;
			}
			if ( isset( $o['btcpay_host'] ) && is_string( $o['btcpay_host'] ) && '' !== $o['btcpay_host'] && rtrim( $o['btcpay_host'], '/' ) !== $o['btcpay_host'] ) {
				$o['btcpay_host'] = rtrim( $o['btcpay_host'], '/' );
				$changed          = true;
			}
			if ( defined( 'COINSNAP_SERVER_URL' ) && 'https://app.coinsnap.io' !== rtrim( (string) COINSNAP_SERVER_URL, '/' ) && empty( $o['coinsnap_api_base'] ) ) {
				$o['coinsnap_api_base'] = rtrim( (string) COINSNAP_SERVER_URL, '/' );
				$changed                = true;
			}
			if ( $changed ) {
				// Written as is: no sanitize callback is registered this early, and none must run (it would send
				// a BTCPay key to the server to check it).
				update_option( Coinsnap_Paywall_Security::OPTIONS, $o );
			}
		}
		delete_option( 'coinsnap_paywall_connection_result' );
	}

	/** Step 2: one statement; rows already in core's table (same invoice) are left as they are. */
	public static function copy_rows(): bool {
		global $wpdb;
		$from = Coinsnap_Paywall_Security::table();
		$to   = Coinsnap_Paywall_Security::core_table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $to ) ) !== $to ) {
			return false;
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names of this plugin.
		$wpdb->query( "INSERT IGNORE INTO {$to} (source_id, transaction_id, customer_name, customer_email, amount, currency, description, payment_provider, payment_invoice_id, payment_status, created_at, updated_at)
			SELECT paywall_id, CONCAT('paywall-', paywall_id, '-', post_id), '', '', amount + 0, currency, '', provider, invoice_id,
				CASE status WHEN 'paid' THEN 'paid' WHEN 'pending' THEN 'unpaid' ELSE 'failed' END, created_at, COALESCE(paid_at, created_at)
			FROM {$from}" );
		return '' === (string) $wpdb->last_error;
	}

	/** Step 3: BATCH pending rows per call, in invoice_id order; true when all are done. */
	public static function record_open_invoices(): bool {
		global $wpdb;
		$after = (string) get_option( self::CURSOR, '' );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			'SELECT invoice_id, amount, currency FROM %i WHERE status = %s AND invoice_id > %s ORDER BY invoice_id ASC LIMIT %d',
			Coinsnap_Paywall_Security::table(), 'pending', $after, self::BATCH
		), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $rows ) ) {
			return false;
		}
		foreach ( $rows as $row ) {
			$amount = Coinsnap_Paywall_Security::normalize_amount( (string) $row['amount'], (string) $row['currency'] );
			if ( null !== $amount ) {
				InvoiceCheck::record( coinsnap_paywall_core(), (string) $row['invoice_id'], $amount, (string) $row['currency'] );
			}
			$after = (string) $row['invoice_id'];
		}
		if ( count( $rows ) < self::BATCH ) {
			return true;
		}
		update_option( self::CURSOR, $after, false );
		return false;
	}
}
