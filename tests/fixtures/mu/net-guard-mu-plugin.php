<?php
defined( 'ABSPATH' ) || exit;
// Test-only (copy into wp-content/mu-plugins of a THROWAWAY site, next to the fakes).
// 1) Records every outgoing HTTP request as [method, host, path, sha1 of the key header, sha1 of the body's
//    "url" field] in option e2e_http_log (priority 0, returns $pre unchanged). Key values are never stored.
// 2) Option e2e_http_throw = 1: every request to the payment providers throws (for the \Throwable checks).
// 3) (priority 20, after the fakes) Option e2e_webhook_list = <HTTP status>: Coinsnap's GET .../webhooks answers that status (401, 403, 429, 500,
//    or 400 with a message other than "No webhooks found."), before the shared fake.
// 3b) Option e2e_refuse_invoice = 1: creating an invoice is refused with a 400 and the server's message, on Coinsnap and
//     on the fake BTCPay Server (as when an amount is below the store's minimum).
// 4) Coinsnap's legacy path /api/stores/... answers 404 like the real API (the shared fake covers only /api/v1/).
// 5) Anything still unanswered after the fakes (priority 1000) is refused: nothing leaves the container.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$key = '';
	foreach ( (array) ( $args['headers'] ?? array() ) as $k => $v ) {
		$k = strtolower( (string) $k );
		if ( 'x-api-key' === $k || 'authorization' === $k ) {
			$key = sha1( preg_replace( '/^token /', '', (string) $v ) );
		}
	}
	$body  = is_array( $args['body'] ?? null ) ? $args['body'] : json_decode( (string) ( $args['body'] ?? '' ), true );
	$log   = (array) get_option( 'e2e_http_log', array() );
	$log[] = array( strtoupper( (string) ( $args['method'] ?? 'GET' ) ), (string) wp_parse_url( $url, PHP_URL_HOST ), (string) wp_parse_url( $url, PHP_URL_PATH ), $key, is_array( $body ) && isset( $body['url'] ) && is_string( $body['url'] ) ? $body['url'] : '' );
	update_option( 'e2e_http_log', $log, false );
	return $pre;
}, 0, 3 );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( get_option( 'e2e_http_throw' ) && preg_match( '#^https://(app\.coinsnap\.io|btcpay\.fake\.test)/#', $url ) ) {
		throw new RuntimeException( 'e2e: provider call throws' );
	}
	return $pre;
}, 1, 3 );

// Priority 20: after the fakes (they answer without looking at an earlier answer), so these switches win.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( get_option( 'e2e_refuse_invoice' ) && 'POST' === strtoupper( (string) ( $args['method'] ?? 'GET' ) ) && preg_match( '#^https://(app\.coinsnap\.io|btcpay\.fake\.test)/api/v1/stores/[^/]+/invoices$#', $url, $m ) ) {
		$h    = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) );
		$body = 'app.coinsnap.io' === $m[1] ? array( 'message' => 'Amount is below the minimum of this store.', 'field' => 'amount' ) : array( array( 'path' => 'amount', 'message' => 'Amount is below the minimum of this store.' ) );
		return array( 'headers' => $h, 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 400, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	$code = (int) get_option( 'e2e_webhook_list', 0 );
	if ( $code > 0 && 'GET' === strtoupper( (string) ( $args['method'] ?? 'GET' ) ) && preg_match( '#^https://app\.coinsnap\.io/api/v1/stores/[^/]+/webhooks$#', $url ) ) {
		$h = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) );
		return array( 'headers' => $h, 'body' => wp_json_encode( array( 'message' => 400 === $code ? 'Bad request' : 'Refused by the e2e switch' ) ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	return $pre;
}, 20, 3 );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false !== $pre || 0 !== strpos( $url, 'https://app.coinsnap.io/api/stores/' ) ) {
		return $pre;
	}
	$h = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'text/html' ) );
	return array( 'headers' => $h, 'body' => 'Not Found', 'response' => array( 'code' => 404, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}, 900, 3 );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false !== $pre ) {
		return $pre;
	}
	return new WP_Error( 'http_request_failed', 'e2e: outgoing request blocked' );
}, 1000, 3 );
