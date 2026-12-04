<?php
/**
 * The webhook added on coinsnap-core, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-paywall/tests/webhook-test.php
 *
 * The webhook only moves a pending row of the plugin's table to paid, through the same check as the visitor's
 * status check; access stays with the token of the visitor who started the payment. Requests go through the REST
 * server (rest_do_request(): the route, its permission_callback with core's signature check, the handler); the
 * payment server is faked with pre_http_request; nothing leaves the site.
 * THROWAWAY TEST SITES ONLY: it overwrites this plugin's settings and webhook record and adds rows. It refuses to run
 * unless COINSNAP_PAYWALL_TEST_SITE=1 is in the environment or the constant is defined in wp-config.php.
 */
if ( ! defined( 'ABSPATH' ) || PHP_SAPI !== 'cli' ) {
	exit;
}
if ( '1' !== (string) getenv( 'COINSNAP_PAYWALL_TEST_SITE' ) && ! ( defined( 'COINSNAP_PAYWALL_TEST_SITE' ) && true === COINSNAP_PAYWALL_TEST_SITE ) ) {
	echo "FAIL refused: throwaway test sites only (COINSNAP_PAYWALL_TEST_SITE=1)\n0 passed, 1 failed\n";
	exit( 1 );
}

$GLOBALS['t_pass']     = 0;
$GLOBALS['t_fail']     = 0;
$GLOBALS['t_invoices'] = array();
$GLOBALS['t_down']     = false;
$GLOBALS['t_calls']    = array();
$GLOBALS['t_hooks']    = 200; // answer of GET .../webhooks
function t_ok( $name, $cond, $detail = '' ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( ! $cond && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	$GLOBALS[ $cond ? 't_pass' : 't_fail' ]++;
}
function t_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method                 = strtoupper( $args['method'] ?? 'GET' );
	$GLOBALS['t_calls'][]   = $method . ' ' . preg_replace( '#/stores/[^/]+#', '/stores/{id}', (string) wp_parse_url( $url, PHP_URL_PATH ) );
	if ( preg_match( '#/stores/[^/]+/webhooks$#', $url ) ) {
		if ( 'GET' === $method ) {
			return 200 === $GLOBALS['t_hooks'] ? t_resp( 200, array_values( (array) get_option( 't_wh_list', array() ) ) ) : t_resp( $GLOBALS['t_hooks'], array( 'code' => 'missing-permission', 'message' => 'Missing permission btcpay.store.webhooks.canmodifywebhooks' ) );
		}
		$b    = json_decode( $args['body'], true );
		$list = (array) get_option( 't_wh_list', array() );
		$id   = 'WH' . ( count( $list ) + 1 );
		$list[ $id ] = array( 'id' => $id, 'url' => $b['url'] );
		update_option( 't_wh_list', $list );
		return t_resp( 200, array( 'id' => $id, 'url' => $b['url'], 'secret' => $b['secret'] ?? '' ) );
	}
	if ( 'POST' === $method && preg_match( '#/stores/[^/]+/invoices$#', $url ) ) {
		$body = json_decode( $args['body'], true );
		$id   = 'whinv' . wp_generate_password( 10, false, false );
		$meta = $body['metadata'] ?? array();
		$GLOBALS['t_invoices'][ $id ] = array( 'id' => $id, 'status' => 'New', 'additionalStatus' => 'None', 'amount' => 2500, 'invoiceAmount' => $body['amount'], 'fiatAmount' => $body['amount'], 'currency' => $body['currency'], 'metadata' => $meta, 'checkoutLink' => 'https://pay.test/i/' . $id );
		if ( false !== strpos( $url, 'btcpay' ) ) {
			$GLOBALS['t_invoices'][ $id ]['amount'] = (string) $body['amount'];
		}
		return t_resp( 200, $GLOBALS['t_invoices'][ $id ] );
	}
	if ( 'GET' === $method && preg_match( '#/invoices/([A-Za-z0-9]+)$#', $url, $m ) ) {
		if ( $GLOBALS['t_down'] ) {
			return t_resp( 500, array( 'message' => 'down' ) );
		}
		return isset( $GLOBALS['t_invoices'][ $m[1] ] ) ? t_resp( 200, $GLOBALS['t_invoices'][ $m[1] ] ) : t_resp( 400, array( 'message' => 'Invoice not found' ) );
	}
	if ( false !== strpos( $url, '/api-keys/current' ) ) {
		return t_resp( 200, array( 'permissions' => array( 'btcpay.store.cancreateinvoice:BS', 'btcpay.store.canviewinvoices:BS', 'btcpay.store.canviewstoresettings:BS' ) ) );
	}
	return new WP_Error( 'http_request_failed', 'offline test' );
}, 10, 3 );

global $wpdb;
$sec   = 'Coinsnap_Paywall_Security';
$table = $sec::table();
$core  = coinsnap_paywall_core();
t_ok( 'setup: coinsnap-core 1.3.0 runs and can take payments', coinsnap_paywall_core_ok() && '1.3.0' === coinsnap_core_active()['version'] );
$secret = str_repeat( 'ab', 32 );
update_option( 'coinsnap_paywall_options', array( 'log_level' => 'info', 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'webhook-test-key', 'coinsnap_store_id' => 'WHSTORE', 'btcpay_host' => 'https://btcpay.webhook.test', 'btcpay_api_key' => 'webhook-test-btckey', 'btcpay_store_id' => 'BS' ) );
update_option( 'coinsnap_paywall_webhook', array( 'coinsnap' => array( 'id' => 'WH0', 'secret' => $secret, 'url' => rest_url( 'coinsnap-paywall/v1/webhook/coinsnap' ), 'store_id' => 'WHSTORE' ), 'btcpay' => array( 'id' => 'BWH0', 'secret' => $secret, 'url' => rest_url( 'coinsnap-paywall/v1/webhook/btcpay' ), 'store_id' => 'BS' ) ), false );
update_option( 'coinsnap_core_records_since', time() - 3 * DAY_IN_SECONDS ); // no grace day: every invoice needs its amount record

$paywall_id = wp_insert_post( array( 'post_type' => 'paywall-shortcode', 'post_status' => 'publish', 'post_title' => 'Webhook wall' ) );
update_post_meta( $paywall_id, '_coinsnap_paywall_currency', 'EUR' );
update_post_meta( $paywall_id, '_coinsnap_paywall_price', '2.50' );
update_post_meta( $paywall_id, '_coinsnap_paywall_duration', '24' );
$post_id  = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Webhook post', 'post_content' => "Teaser [paywall_payment id=\"$paywall_id\"] Paid part" ) );
$other_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Other post', 'post_content' => "Teaser [paywall_payment id=\"$paywall_id\"] Paid part" ) );

function t_visitor( $token = null ) {
	foreach ( array_keys( $_COOKIE ) as $k ) {
		unset( $_COOKIE[ $k ] );
	}
	if ( null !== $token ) {
		$_COOKIE[ Coinsnap_Paywall_Security::TOKEN_COOKIE ] = $token;
	}
}
function t_start( $post_id ) {
	$link = Coinsnap_Paywall_Security::start_payment( $post_id );
	return array( (string) array_key_last( $GLOBALS['t_invoices'] ), $_COOKIE[ Coinsnap_Paywall_Security::TOKEN_COOKIE ] ?? '', $link );
}
/** A webhook through the REST server. $sign: 'ok' | 'none' | 'wrong' | 'stale'. */
function t_webhook( $provider, $invoice_id, $sign = 'ok', $type = 'Settled', $secret = null ) {
	$secret = $secret ?? str_repeat( 'ab', 32 );
	$body   = wp_json_encode( array( 'type' => 'btcpay' === $provider ? 'Invoice' . $type : $type, 'invoiceId' => $invoice_id, 'metadata' => array( 'orderId' => 'x' ) ) );
	$r      = new WP_REST_Request( 'POST', '/coinsnap-paywall/v1/webhook/' . $provider );
	$r->set_header( 'Content-Type', 'application/json' );
	$r->set_body( $body );
	$key = 'wrong' === $sign ? 'not-the-secret' : $secret;
	$ts  = 'stale' === $sign ? time() - 600 : time();
	if ( 'none' !== $sign ) {
		if ( 'btcpay' === $provider ) {
			$r->set_header( 'BTCPay-Sig', 'sha256=' . hash_hmac( 'sha256', $body, $key ) );
		} else {
			$r->set_header( 'X-Coinsnap-Signature', 't=' . $ts . ',v1=' . hash_hmac( 'sha256', $ts . '.' . $body, $key ) );
		}
	}
	return rest_do_request( $r )->get_status();
}
function t_row( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE invoice_id = %s', Coinsnap_Paywall_Security::table(), $id ), ARRAY_A );
}
function t_core_row( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE payment_invoice_id = %s', Coinsnap_Paywall_Security::core_table(), $id ), ARRAY_A );
}
function t_log() {
	$f = glob( wp_upload_dir( null, false )['basedir'] . '/paywall-logs/paywall-*.log' );
	return $f ? (string) file_get_contents( $f[0] ) : '';
}
rest_get_server(); // routes

// Routes.
$routes = array_keys( rest_get_server()->get_routes( 'coinsnap-paywall/v1' ) );
t_ok( 'the plugin\'s REST routes are exactly its two webhooks', array( '/coinsnap-paywall/v1', '/coinsnap-paywall/v1/webhook/btcpay', '/coinsnap-paywall/v1/webhook/coinsnap' ) === ( sort( $routes ) ? $routes : $routes ), implode( ', ', $routes ) );

// 1. Visitor A starts, closes the tab; the signed webhook alone records the payment.
t_visitor();
list( $inv, $token_a ) = t_start( $post_id );
t_ok( 'A started a payment: pending row with A\'s token', 'pending' === ( t_row( $inv )['status'] ?? '' ) && hash( 'sha256', $token_a ) === t_row( $inv )['token_hash'] );
$GLOBALS['t_invoices'][ $inv ]['status'] = 'Settled';
$code    = t_webhook( 'coinsnap', $inv );
$row     = t_row( $inv );
$expires = $row['access_expires'] ?? null;
t_ok( "signed Settled webhook for a pending row, visitor never polled: 200 ($code), row paid, access_expires set", 200 === $code && 'paid' === $row['status'] && null !== $expires && abs( strtotime( $expires . ' UTC' ) - time() - DAY_IN_SECONDS ) < 120 );
t_ok( 'core\'s row is paid too (transactions page)', 'paid' === ( t_core_row( $inv )['payment_status'] ?? '' ) );
t_visitor( $token_a );
t_ok( 'has_access() is true for A\'s token', $sec::has_access( $post_id ) );
t_ok( 'not for another post with the same paywall', ! $sec::has_access( $other_id ) );
$n0 = count( $GLOBALS['t_calls'] );
t_ok( 'then A\'s browser asks: paid, without asking the API again', true === $sec::refresh_access( $post_id )['paid'] && count( $GLOBALS['t_calls'] ) === $n0 );
t_ok( 'expiry unchanged by the browser check', $expires === t_row( $inv )['access_expires'] );
sleep( 1 );
t_ok( 'webhook replayed: 200, expiry unchanged (access not extended)', 200 === t_webhook( 'coinsnap', $inv ) && $expires === t_row( $inv )['access_expires'] );

// 1b. Act once in the database: two confirmations that both read the row while it was still pending (a webhook and
// the browser at the same moment) give one 'access granted'; the second changes nothing (the conditional UPDATE).
t_visitor();
list( $inv_s ) = t_start( $post_id );
$stale = t_row( $inv_s );
$GLOBALS['t_invoices'][ $inv_s ]['status'] = 'Settled';
$n_granted = substr_count( t_log(), 'access granted invoice=' . $inv_s );
$first     = $sec::confirm_invoice( $stale );
$after1    = t_row( $inv_s );
sleep( 1 );
$second = $sec::confirm_invoice( $stale ); // the same stale, pending copy of the row
$after2 = t_row( $inv_s );
t_ok( 'two confirmations of one stale pending row: paid once; paid_at and access_expires unchanged by the second; one "access granted" line', 'paid' === $first && 'paid' === $after1['status'] && $after1['paid_at'] === $after2['paid_at'] && $after1['access_expires'] === $after2['access_expires'] && 1 === substr_count( t_log(), 'access granted invoice=' . $inv_s ) - $n_granted, wp_json_encode( array( $first, $second, $after1['paid_at'], $after2['paid_at'] ) ) );

// 2. A second visitor and a third party never get A's access.
t_visitor();
t_ok( 'a visitor without A\'s token has no access after the webhook', ! $sec::has_access( $post_id ) && false === $sec::refresh_access( $post_id )['paid'] );
t_visitor( str_repeat( 'c', 64 ) );
t_ok( 'a made-up token has no access', ! $sec::has_access( $post_id ) );
$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
t_visitor();
list( $inv_b, $token_b ) = t_start( $post_id ); // B's own pending invoice
t_webhook( 'coinsnap', $inv ); // A's paid invoice again
t_visitor( $token_b );
t_ok( 'B cannot use A\'s paid invoice: B has no access, B\'s row still pending', ! $sec::has_access( $post_id ) && 'pending' === t_row( $inv_b )['status'] );
t_ok( 'webhooks never create a row', $before + 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) );

// 3. Refused webhooks change nothing.
$GLOBALS['t_invoices'][ $inv_b ]['status'] = 'Settled';
foreach ( array( 'none', 'wrong', 'stale' ) as $sign ) {
	$c = t_webhook( 'coinsnap', $inv_b, $sign );
	t_ok( "$sign signature: refused ($c), row pending", 401 === $c && 'pending' === t_row( $inv_b )['status'] );
}
$c = t_webhook( 'btcpay', $inv_b, 'ok' );
t_ok( "a Coinsnap invoice sent to the BTCPay route (signed with the BTCPay secret): 200 ($c), row pending", 200 === $c && 'pending' === t_row( $inv_b )['status'] );
$rec = get_option( 'coinsnap_paywall_webhook' );
$rec['coinsnap']['store_id'] = 'OTHERSTORE';
update_option( 'coinsnap_paywall_webhook', $rec, false );
$c = t_webhook( 'coinsnap', $inv_b, 'ok' );
t_ok( "secret saved for another store: refused ($c), row pending", 401 === $c && 'pending' === t_row( $inv_b )['status'] );
$rec['coinsnap']['store_id'] = 'WHSTORE';
update_option( 'coinsnap_paywall_webhook', $rec, false );

// 4. Unknown invoice, API down, wrong post, forged status.
$n0 = count( $GLOBALS['t_calls'] );
$c  = t_webhook( 'coinsnap', 'noSuchInvoice123' );
t_ok( "Settled for an invoice that has no plugin row: 200 ($c), no API call, logged 'unknown invoice'", 200 === $c && count( $GLOBALS['t_calls'] ) === $n0 && false !== strpos( t_log(), 'unknown invoice invoice=noSuchInvoice123' ) );
$GLOBALS['t_down'] = true;
$c                 = t_webhook( 'coinsnap', $inv_b );
$GLOBALS['t_down'] = false;
t_ok( "API 500: 503 ($c), row pending (the server sends it again)", 503 === $c && 'pending' === t_row( $inv_b )['status'] );
t_visitor();
list( $inv_c ) = t_start( $post_id );
$GLOBALS['t_invoices'][ $inv_c ]['status']             = 'Settled';
$GLOBALS['t_invoices'][ $inv_c ]['metadata']['postId'] = (string) $other_id;
t_ok( 'Settled, metadata.postId of another post: 200, row invalid, no access', 200 === t_webhook( 'coinsnap', $inv_c ) && 'invalid' === t_row( $inv_c )['status'] && ! $sec::has_access( $post_id ) );
list( $inv_d ) = t_start( $post_id );
$GLOBALS['t_invoices'][ $inv_d ]['status']        = 'Settled';
$GLOBALS['t_invoices'][ $inv_d ]['invoiceAmount'] = 0.01;
$GLOBALS['t_invoices'][ $inv_d ]['fiatAmount']    = 0.01;
t_ok( 'Settled for 0.01 EUR instead of 2.50: row invalid, no access', 200 === t_webhook( 'coinsnap', $inv_d ) && 'invalid' === t_row( $inv_d )['status'] && ! $sec::has_access( $post_id ) );
list( $inv_e ) = t_start( $post_id );
$c = t_webhook( 'coinsnap', $inv_e ); // API says New
t_ok( "signed 'Settled' webhook for an invoice the API says is New: 200 ($c), row pending, SECURITY 'forged status' logged", 200 === $c && 'pending' === t_row( $inv_e )['status'] && false !== strpos( t_log(), 'SECURITY reason=forged status invoice=' . $inv_e ) );
// Amount record removed (as if lost): core refuses, the plugin never grants access without it.
$GLOBALS['t_invoices'][ $inv_e ]['status'] = 'Settled';
delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|' . $inv_e ) );
t_webhook( 'coinsnap', $inv_e );
t_ok( 'Settled in full but core has no amount record (outside its grace day): not paid, row left pending (not closed), logged', 'pending' === t_row( $inv_e )['status'] && false !== strpos( t_log(), 'refused by core (amount record or payment row missing, or another amount field): left pending invoice=' . $inv_e ) );
\CoinsnapCore\Webhook\InvoiceCheck::record( $core, $inv_e, '2.50', 'EUR' );
t_ok( 'the amount record back: the next webhook records the payment', 200 === t_webhook( 'coinsnap', $inv_e ) && 'paid' === t_row( $inv_e )['status'] );
// SATS paywall on Coinsnap: the plugin's own check accepts `amount` (what 1.3.3 read) or `invoiceAmount`; core reads
// only invoiceAmount (fallback fiatAmount). If real Coinsnap put the sats only in `amount`, core would refuse: the row
// stays pending and the log says why (not closed for good). With invoiceAmount = the sats both pass.
$pw_s = wp_insert_post( array( 'post_type' => 'paywall-shortcode', 'post_status' => 'publish', 'post_title' => 'Sats wall' ) );
update_post_meta( $pw_s, '_coinsnap_paywall_currency', 'SATS' );
update_post_meta( $pw_s, '_coinsnap_paywall_price', '2100' );
update_post_meta( $pw_s, '_coinsnap_paywall_duration', '24' );
$post_s = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Sats post', 'post_content' => "Teaser [paywall_payment id=\"$pw_s\"] Paid part" ) );
t_visitor();
list( $inv_h, $token_h ) = t_start( $post_s );
$GLOBALS['t_invoices'][ $inv_h ] = array_merge( $GLOBALS['t_invoices'][ $inv_h ], array( 'status' => 'Settled', 'amount' => 2100, 'invoiceAmount' => null, 'fiatAmount' => null ) );
t_webhook( 'coinsnap', $inv_h );
t_ok( 'SATS, sats only in `amount`: plugin check passes, core refuses: row left pending, logged, no access', 'pending' === t_row( $inv_h )['status'] && false !== strpos( t_log(), 'left pending invoice=' . $inv_h ) && ! $sec::has_access( $post_s ) );
$GLOBALS['t_invoices'][ $inv_h ]['invoiceAmount'] = 2100;
t_visitor( $token_h );
t_ok( 'SATS, invoiceAmount = the sats (as Coinsnap documents it): paid, the visitor reads the post', 200 === t_webhook( 'coinsnap', $inv_h ) && 'paid' === t_row( $inv_h )['status'] && $sec::has_access( $post_s ) );
wp_delete_post( $post_s, true );
wp_delete_post( $pw_s, true );
// Inside core's grace day after an update core accepts an invoice without amount record whatever its amount: the
// plugin's own check against its row still refuses a wrong amount.
update_option( 'coinsnap_core_records_since', time() - 60 );
t_visitor();
list( $inv_g, $token_g ) = t_start( $post_id );
delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|' . $inv_g ) );
$GLOBALS['t_invoices'][ $inv_g ]['status']        = 'Settled';
$GLOBALS['t_invoices'][ $inv_g ]['invoiceAmount'] = 0.01;
$GLOBALS['t_invoices'][ $inv_g ]['fiatAmount']    = 0.01;
t_webhook( 'coinsnap', $inv_g );
t_visitor( $token_g );
t_ok( 'core\'s grace day, no amount record, Settled for 0.01 EUR: the plugin\'s own amount check refuses it', 'invalid' === t_row( $inv_g )['status'] && ! $sec::has_access( $post_id ) );
update_option( 'coinsnap_core_records_since', time() - 3 * DAY_IN_SECONDS );

// 5. The webhook does not touch rows of 1.3.1/1.3.2 invoices (they have no row) and the old cookie path is unchanged.
t_ok( 'no webhook created a row for an unknown invoice', null === t_row( 'noSuchInvoice123' ) );

// 6. BTCPay key from 1.3.3 (no webhook permission): registration fails, payments still work.
update_option( 'coinsnap_paywall_options', array( 'log_level' => 'info', 'payment_provider' => 'btcpay', 'btcpay_host' => 'https://btcpay.webhook.test', 'btcpay_api_key' => 'webhook-test-btckey', 'btcpay_store_id' => 'BS' ) );
delete_option( 'coinsnap_paywall_webhook' );
delete_transient( \CoinsnapCore\Webhook\Registrar::backoff_key( $core ) );
$GLOBALS['t_hooks'] = 403;
$n0                 = count( $GLOBALS['t_calls'] );
$res                = \CoinsnapCore\Webhook\Registrar::ensure( $core );
$writes             = array_filter( array_slice( $GLOBALS['t_calls'], $n0 ), function ( $c ) { return 0 !== strpos( $c, 'GET' ); } );
t_ok( 'BTCPay list answers 403: nothing registered, the reason and HTTP status kept for the notice', false === $res['ok'] && 403 === $res['status'] && array() === $writes && ! \CoinsnapCore\Webhook\Registrar::is_connected( $core ) && '' !== \CoinsnapCore\Webhook\Registrar::last_error( $core ) && 403 === (int) ( get_transient( \CoinsnapCore\Webhook\Registrar::backoff_key( $core ) )['status'] ?? 0 ), wp_json_encode( $res ) );
t_visitor();
list( $inv_f, $token_f, $link ) = t_start( $post_id );
$GLOBALS['t_invoices'][ $inv_f ]['status'] = 'Settled';
t_ok( 'with that key, create_invoice + check_access still grant access', is_string( $link ) && true === $sec::refresh_access( $post_id )['paid'] && $sec::has_access( $post_id ) );
$GLOBALS['t_hooks'] = 200;

// 7. The public AJAX actions for visitors are exactly the three of 1.3.3.
$public = array();
foreach ( array_keys( $GLOBALS['wp_filter'] ) as $hook ) {
	if ( 0 === strpos( $hook, 'wp_ajax_nopriv_' ) && false !== strpos( $hook, 'coinsnap' ) ) {
		$public[] = substr( $hook, 15 );
	}
}
sort( $public );
t_ok( 'public AJAX actions: start payment (two names) and status check only', array( 'coinsnap_create_invoice', 'coinsnap_paywall_check_access', 'coinsnap_paywall_create_invoice' ) === $public, implode( ', ', $public ) );
t_ok( 'the log has no API key, secret or store ID', false === strpos( t_log(), 'webhook-test-key' ) && false === strpos( t_log(), $secret ) && false === strpos( t_log(), 'WHSTORE' ) );

wp_delete_post( $post_id, true );
wp_delete_post( $other_id, true );
wp_delete_post( $paywall_id, true );
delete_option( 't_wh_list' );
t_visitor();
echo $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] ? 1 : 0 );
