<?php
/**
 * Connection status and refusal reasons, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-paywall/tests/connection-reason-test.php
 *
 * - The Coinsnap status line needs no coingecko rates: a rates service that is down, rate-limited or
 *   answering nonsense changes nothing for Coinsnap and is an error result (no warning, nothing thrown) for BTCPay.
 * - A failed store lookup tells the admin why (HTTP status and the server's own message, plain text, 200 chars).
 * - A refused invoice is logged with status and message; the visitor's reply stays generic.
 * The API is faked with pre_http_request; nothing leaves the site.
 * It overwrites this plugin's settings: never run it on a real site.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['t_fail']  = 0;
$GLOBALS['t_gecko'] = 'down';
$GLOBALS['t_calls'] = 0;
$GLOBALS['t_store'] = array( 401, array( 'message' => 'Unauthorized' ) );
$GLOBALS['t_inv']   = array( 400, array( 'message' => 'Amount must be a number greater than 0.', 'field' => 'amount' ) );
function t_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['t_fail'] += $cond ? 0 : 1;
}
function t_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( $args['method'] ?? 'GET' );
	if ( false !== strpos( $url, 'api.coingecko.com' ) ) {
		$GLOBALS['t_calls']++;
		if ( 'down' === $GLOBALS['t_gecko'] ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28' );
		}
		if ( 'limit' === $GLOBALS['t_gecko'] ) {
			return t_resp( 429, array( 'status' => array( 'error_code' => 429 ) ) );
		}
		if ( 'garbage' === $GLOBALS['t_gecko'] ) {
			return t_resp( 200, '<html>' );
		}
		return t_resp( 200, array( 'rates' => array( 'btc' => array( 'value' => 1 ), 'eur' => array( 'value' => 50000 ) ) ) );
	}
	if ( 'POST' === $method && preg_match( '#/invoices$#', $url ) ) {
		return t_resp( $GLOBALS['t_inv'][0], $GLOBALS['t_inv'][1] );
	}
	if ( 'down' === $GLOBALS['t_store'] ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28' );
	}
	return t_resp( $GLOBALS['t_store'][0], $GLOBALS['t_store'][1] );
}, 99, 3 );

// PHP warnings count as failures: the status line must not depend on a missing array key.
$GLOBALS['t_warnings'] = 0;
set_error_handler( function ( $no, $str, $file ) {
	if ( false !== strpos( $file, 'coinsnap-paywall' ) ) {
		$GLOBALS['t_warnings']++;
	}
	return false;
}, E_WARNING | E_NOTICE );

$client = new Coinsnap_Paywall_Client();
foreach ( array( 'down', 'limit', 'garbage' ) as $mode ) {
	$GLOBALS['t_gecko'] = $mode;
	$GLOBALS['t_calls'] = 0;
	$r                  = $client->checkPaymentData( 0, 'EUR', 'coinsnap', 'calculation' );
	t_ok( "rates $mode: the Coinsnap minimum amount is still shown", true === ( $r['result'] ?? null ) && 0.01 === ( $r['min_value'] ?? null ) );
	t_ok( "rates $mode: Coinsnap makes no rates request", 0 === $GLOBALS['t_calls'] );
	try {
		$r = $client->checkPaymentData( 0, 'EUR', 'lightning', 'calculation' );
	} catch ( \Throwable $e ) {
		$r = array( 'thrown' => true );
	}
	t_ok( "rates $mode: BTCPay gets an error result, nothing is thrown", false === ( $r['result'] ?? null ) && 'ratesLoadingError' === ( $r['error'] ?? '' ) );
	t_ok( "rates $mode: BTCPay asks once, without retries", 1 === $GLOBALS['t_calls'] );
}
t_ok( 'no PHP warning from the plugin while rates are missing', 0 === $GLOBALS['t_warnings'] );
$GLOBALS['t_gecko'] = 'ok';
$r                  = $client->checkPaymentData( 0, 'EUR', 'lightning', 'calculation' );
t_ok( 'BTCPay with rates: a minimum amount is calculated', true === ( $r['result'] ?? null ) && isset( $r['min_value'] ) );

// Store lookup: the admin's status line names the cause.
$store = $client->getStore( 'https://app.coinsnap.io', 'SECRETKEY123', 'STORE1' );
t_ok( 'refused key: status and reason', 'HTTP 401: Unauthorized' === CoinsnapPaywall::connectionProblem( $store ) );
$GLOBALS['t_store'] = array( 500, '<html>SECRETKEY123</html>' );
$store              = $client->getStore( 'https://app.coinsnap.io', 'SECRETKEY123', 'STORE1' );
t_ok( 'a reply without a message gives the status only, not the raw body', 'HTTP 500' === CoinsnapPaywall::connectionProblem( $store ) );
$GLOBALS['t_store'] = array( 403, array( 'message' => '<b>No</b> <script>x</script>' . str_repeat( 'y', 400 ) ) );
$text               = CoinsnapPaywall::connectionProblem( $client->getStore( 'https://app.coinsnap.io', 'k', 'STORE1' ) );
t_ok( 'HTML in the reason is removed and it is capped at 200 characters', false === strpos( $text, '<' ) && strlen( $text ) <= 210 );
$GLOBALS['t_store'] = 'down';
$text               = CoinsnapPaywall::connectionProblem( $client->getStore( 'https://app.coinsnap.io', 'k', 'STORE1' ) );
t_ok( 'unreachable server: a fixed text, not the transport error', '' !== $text && false === strpos( $text, 'cURL' ) );

// A refused invoice: logged with status and message.
$paywall_id = wp_insert_post( array( 'post_type' => 'paywall-shortcode', 'post_status' => 'publish', 'post_title' => 'Wall' ) );
update_post_meta( $paywall_id, '_coinsnap_paywall_currency', 'EUR' );
update_post_meta( $paywall_id, '_coinsnap_paywall_price', '2.50' );
update_post_meta( $paywall_id, '_coinsnap_paywall_duration', '48' );
$post_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Guide', 'post_content' => "Teaser [paywall_payment id=$paywall_id] Paid part" ) );
$before  = get_option( 'coinsnap_paywall_options' );
update_option( 'coinsnap_paywall_options', array( 'provider' => 'coinsnap', 'coinsnap_api_key' => 'SECRETKEY123', 'coinsnap_store_id' => 'STORE1' ) );
$log_file = tempnam( sys_get_temp_dir(), 'pw' );
$old_log  = ini_set( 'error_log', $log_file );
$link     = Coinsnap_Paywall_Security::start_payment( $post_id );
ini_set( 'error_log', (string) $old_log );
$log = (string) file_get_contents( $log_file );
unlink( $log_file );
t_ok( 'a refused invoice starts no payment', null === $link );
t_ok( 'the log has the status and the reason', false !== strpos( $log, 'invoice create failed status=400 message=Amount must be a number greater than 0.' ) );
t_ok( 'the log has no API key and no store ID', false === strpos( $log, 'SECRETKEY123' ) && false === strpos( $log, 'STORE1' ) );

wp_delete_post( $post_id, true );
wp_delete_post( $paywall_id, true );
if ( false === $before ) {
	delete_option( 'coinsnap_paywall_options' );
} else {
	update_option( 'coinsnap_paywall_options', $before );
}
restore_error_handler();
echo ( 0 === $GLOBALS['t_fail'] ) ? "ALL PASSED\n" : "FAILED: {$GLOBALS['t_fail']}\n";
exit( $GLOBALS['t_fail'] ? 1 : 0 );
