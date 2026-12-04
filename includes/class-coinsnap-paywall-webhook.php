<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapCore\Rest\WebhookHelper;

/**
 * Webhooks from Coinsnap and BTCPay Server, so a payment is recorded even when the buyer closed the checkout
 * page before the browser asked: POST /wp-json/coinsnap-paywall/v1/webhook/coinsnap and .../webhook/btcpay.
 *
 * A webhook never grants access by itself. It can only move a pending row of this plugin's table to paid, through
 * the same Coinsnap_Paywall_Security::confirm_invoice() as the visitor's status check (API status, paywall and
 * post IDs, amount and currency, once). The row belongs to the token of the visitor who started the payment, so
 * only that visitor gets access (Coinsnap_Paywall_Security::has_access()). No row is ever created here.
 *
 * Order (guide, "Webhook handler"): signature first (core's WebhookHelper::check_request() as the route's
 * permission_callback: no secret, a wrong or stale signature, or a secret saved for another store -> 401, logged);
 * then only the invoice ID is read from the body; the plugin's own row; the API; 503 when the API could not be
 * asked, so the server sends the webhook again; 200 otherwise.
 */
class Coinsnap_Paywall_Webhook {

	public static function register(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
	}

	public static function routes(): void {
		foreach ( [ 'coinsnap', 'btcpay' ] as $provider ) {
			register_rest_route( 'coinsnap-paywall/v1', '/webhook/' . $provider, [
				'methods'             => 'POST',
				// Public on purpose; nothing runs unless the signature is valid. With a core copy too old for this
				// plugin every webhook is refused (the payment server sends it again later).
				'permission_callback' => function ( $request ) use ( $provider ) {
					return coinsnap_paywall_core_ok() && WebhookHelper::check_request( coinsnap_paywall_core(), $provider, $request );
				},
				'callback'            => function ( $request ) use ( $provider ) {
					return self::handle( $provider, $request );
				},
			] );
		}
	}

	/**
	 * @param string           $provider 'coinsnap' or 'btcpay' (the route).
	 * @param \WP_REST_Request $request  Signed request.
	 * @return \WP_REST_Response
	 */
	public static function handle( string $provider, $request ) {
		$data      = json_decode( (string) $request->get_body(), true );
		$data      = is_array( $data ) ? $data : [];
		$invoiceId = ( isset( $data['invoiceId'] ) && is_string( $data['invoiceId'] ) ) ? $data['invoiceId'] : '';
		$type      = ( isset( $data['type'] ) && is_string( $data['type'] ) ) ? $data['type'] : '';
		if ( '' === $invoiceId || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $invoiceId ) ) {
			return new \WP_REST_Response( [ 'received' => true ], 200 );
		}

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE invoice_id = %s', Coinsnap_Paywall_Security::table(), $invoiceId ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $row ) ) {
			// Not an invoice this plugin created (or the dashboard's test webhook): nothing to do, no API call.
			Coinsnap_Paywall_Security::log( 'info', 'webhook: unknown invoice', $invoiceId );
			return new \WP_REST_Response( [ 'received' => true ], 200 );
		}
		if ( $row['provider'] !== $provider ) {
			Coinsnap_Paywall_Security::log( 'security', 'webhook: invoice of the other provider', $invoiceId );
			return new \WP_REST_Response( [ 'received' => true ], 200 );
		}
		if ( Coinsnap_Paywall_Security::provider() !== $provider ) {
			// The settings now use the other provider: this invoice can't be asked about (as in the status check).
			Coinsnap_Paywall_Security::log( 'info', 'webhook: provider not selected', $invoiceId );
			return new \WP_REST_Response( [ 'received' => true ], 200 );
		}
		if ( 'pending' !== $row['status'] ) {
			// Paid already (a retry or a replay) or closed: nothing changes, access is never extended.
			return new \WP_REST_Response( [ 'received' => true ], 200 );
		}

		$result = Coinsnap_Paywall_Security::confirm_invoice( $row );
		if ( 'retry' === $result ) {
			return new \WP_REST_Response( [ 'received' => false ], 503 );
		}
		if ( 'pending' === $result && in_array( $type, [ 'Settled', 'InvoiceSettled', 'InvoicePaymentSettled' ], true ) ) {
			// Signed, says paid, but the API says it is not (guide: "forged status").
			Coinsnap_Paywall_Security::log( 'security', 'forged status', $invoiceId );
		}
		return new \WP_REST_Response( [ 'received' => true ], 200 );
	}
}
