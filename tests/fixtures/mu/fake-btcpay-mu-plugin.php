<?php
defined( 'ABSPATH' ) || exit;
// Test-only fake of BTCPay Server at https://btcpay.fake.test (copy into wp-content/mu-plugins of a THROWAWAY site).
// Store BTCSTORE1. Keys and their permissions: option fake_btcpay_keys [ key => [ permissions ] ]; by default
//   BTCKEY_fake5678     the four store permissions core asks for (BTCSTORE1)
//   BTCKEY_old3perm     the three permissions Coinsnap Bitcoin Paywall 1.3.3 asked for (no webhook permission)
//   BTCKEY_unrestricted "unrestricted" (must be refused everywhere)
// State: fake_btc_invoices, fake_btc_webhooks, fake_btcpay_down (1 = invoice GET answers 502).
// Every request is appended to option fake_btc_log as "METHOD path" (no headers, no bodies).
// Webhooks need btcpay.store.webhooks.canmodifywebhooks, as on a real BTCPay Server: without it 403.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$host = 'https://btcpay.fake.test';
	if ( 0 !== strpos( $url, $host . '/' ) ) {
		return $pre;
	}
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	$log    = (array) get_option( 'fake_btc_log', array() );
	$log[]  = $method . ' ' . $path;
	update_option( 'fake_btc_log', $log, false );

	$resp = function ( $code, $body ) {
		$h = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) );
		return array( 'headers' => $h, 'body' => null === $body ? '' : wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};
	$auth = '';
	foreach ( (array) ( $args['headers'] ?? array() ) as $k => $v ) {
		if ( 'authorization' === strtolower( (string) $k ) ) {
			$auth = (string) $v;
		}
	}
	$key  = 0 === strpos( $auth, 'token ' ) ? substr( $auth, 6 ) : '';
	$keys = get_option( 'fake_btcpay_keys', false );
	if ( ! is_array( $keys ) ) {
		$keys = array(
			'BTCKEY_fake5678'     => array(
				'btcpay.store.canviewinvoices:BTCSTORE1',
				'btcpay.store.cancreateinvoice:BTCSTORE1',
				'btcpay.store.canviewstoresettings:BTCSTORE1',
				'btcpay.store.webhooks.canmodifywebhooks:BTCSTORE1',
			),
			'BTCKEY_old3perm'     => array(
				'btcpay.store.cancreateinvoice:BTCSTORE1',
				'btcpay.store.canviewinvoices:BTCSTORE1',
				'btcpay.store.canviewstoresettings:BTCSTORE1',
			),
			'BTCKEY_unrestricted' => array( 'unrestricted' ),
		);
	}
	if ( '' === $key || ! isset( $keys[ $key ] ) ) {
		return $resp( 401, array( 'code' => 'unauthenticated', 'message' => 'Authentication is required for accessing this endpoint' ) );
	}
	$perms = $keys[ $key ];
	if ( '/api/v1/api-keys/current' === $path && 'GET' === $method ) {
		return $resp( 200, array( 'apiKey' => 'hidden', 'label' => 'test', 'permissions' => array_values( $perms ) ) );
	}
	if ( '/api/v1/stores' === $path && 'GET' === $method ) {
		return $resp( 200, array( array( 'id' => 'BTCSTORE1', 'name' => 'Fake BTCPay store' ) ) );
	}
	$base = '/api/v1/stores/BTCSTORE1';
	if ( 0 !== strpos( $path, $base ) ) {
		return $resp( 403, array( 'code' => 'missing-permission', 'message' => 'Missing permission' ) );
	}
	$can  = function ( $p ) use ( $perms ) {
		return in_array( 'unrestricted', $perms, true ) || in_array( $p . ':BTCSTORE1', $perms, true );
	};
	$rest     = rtrim( substr( $path, strlen( $base ) ), '/' );
	$body     = json_decode( (string) ( $args['body'] ?? '' ), true );
	$body     = is_array( $body ) ? $body : array();
	$invoices = (array) get_option( 'fake_btc_invoices', array() );
	$webhooks = (array) get_option( 'fake_btc_webhooks', array() );

	if ( '' === $rest && 'GET' === $method ) {
		return $resp( 200, array( 'id' => 'BTCSTORE1', 'name' => 'Fake BTCPay store', 'defaultCurrency' => 'EUR' ) );
	}
	if ( '/payment-methods' === $rest && 'GET' === $method ) {
		return $resp( 200, array( array( 'paymentMethodId' => 'BTC-LN', 'enabled' => true ), array( 'paymentMethodId' => 'BTC-CHAIN', 'enabled' => true ) ) );
	}
	if ( '/invoices' === $rest && 'POST' === $method ) {
		$n  = (int) get_option( 'fake_btc_seq', 0 ) + 1;
		update_option( 'fake_btc_seq', $n, false );
		$id = 'BTCINV' . $n;
		$invoices[ $id ] = array(
			'id'               => $id,
			'storeId'          => 'BTCSTORE1',
			'amount'           => (string) ( $body['amount'] ?? '0' ),
			'currency'         => (string) ( $body['currency'] ?? 'EUR' ),
			'status'           => 'New',
			'additionalStatus' => 'None',
			'metadata'         => (array) ( $body['metadata'] ?? array() ),
			'checkoutLink'     => $host . '/i/' . $id,
			'createdTime'      => time(),
		);
		update_option( 'fake_btc_invoices', $invoices, false );
		return $resp( 200, $invoices[ $id ] );
	}
	if ( preg_match( '#^/invoices/([A-Za-z0-9_-]+)$#', $rest, $m ) && 'GET' === $method ) {
		if ( get_option( 'fake_btcpay_down' ) ) {
			return $resp( 502, null );
		}
		return isset( $invoices[ $m[1] ] ) ? $resp( 200, $invoices[ $m[1] ] ) : $resp( 404, array( 'code' => 'invoice-not-found', 'message' => 'The invoice was not found' ) );
	}
	if ( 0 === strpos( $rest, '/webhooks' ) && ! $can( 'btcpay.store.webhooks.canmodifywebhooks' ) ) {
		return $resp( 403, array( 'code' => 'missing-permission', 'message' => 'Missing permission btcpay.store.webhooks.canmodifywebhooks' ) );
	}
	if ( '/webhooks' === $rest && 'GET' === $method ) {
		$public = array();
		foreach ( $webhooks as $w ) {
			$public[] = array( 'id' => $w['id'], 'url' => $w['url'], 'enabled' => true, 'authorizedEvents' => $w['authorizedEvents'] ?? array() );
		}
		return $resp( 200, $public );
	}
	if ( '/webhooks' === $rest && 'POST' === $method ) {
		$n      = (int) get_option( 'fake_btc_wh_seq', 0 ) + 1;
		update_option( 'fake_btc_wh_seq', $n, false );
		$id     = 'BTCWH' . $n;
		$secret = ! empty( $body['secret'] ) ? (string) $body['secret'] : bin2hex( random_bytes( 16 ) );
		$webhooks[ $id ] = array( 'id' => $id, 'url' => (string) ( $body['url'] ?? '' ), 'secret' => $secret, 'authorizedEvents' => $body['authorizedEvents'] ?? array() );
		update_option( 'fake_btc_webhooks', $webhooks, false );
		return $resp( 200, array( 'id' => $id, 'url' => $webhooks[ $id ]['url'], 'secret' => $secret ) );
	}
	if ( preg_match( '#^/webhooks/([A-Za-z0-9_-]+)$#', $rest, $m ) ) {
		if ( ! isset( $webhooks[ $m[1] ] ) ) {
			return $resp( 404, null );
		}
		if ( 'DELETE' === $method ) {
			unset( $webhooks[ $m[1] ] );
			update_option( 'fake_btc_webhooks', $webhooks, false );
			return $resp( 200, null );
		}
		if ( 'PUT' === $method ) {
			foreach ( array( 'url', 'secret', 'authorizedEvents' ) as $k ) {
				if ( array_key_exists( $k, $body ) ) {
					$webhooks[ $m[1] ][ $k ] = $body[ $k ];
				}
			}
			update_option( 'fake_btc_webhooks', $webhooks, false );
			return $resp( 200, array( 'id' => $m[1], 'url' => $webhooks[ $m[1] ]['url'] ) );
		}
	}
	return $resp( 404, null );
}, 10, 3 );
