<?php
/**
 * What version 1.3.2 changed for merchants and readers, checked on this code base. Run inside a throwaway
 * WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-paywall/tests/v132-parity-test.php
 *
 * One block per 1.3.2 change:
 *   A  price, currency, duration and return URL come from the paywall, not from the browser
 *   B  access only after the payment server confirms this visitor's own invoice, paid in full
 *   C  the status check tells the browser paid yes/no, never the invoice
 *   D  one payment unlocks the post for the visitor who paid, not for others; no PHP session is used
 *   E  a payment started with 1.3.1 or 1.3.2 (invoice ID in the coinsnap_initiated_ cookie) still counts after the update
 *   F  the BTCPay Server connect callback works (1.3.1 stopped with a fatal error there)
 *   G  texts say "Coinsnap Bitcoin Paywall"; the plugin can be activated per site on a multisite
 *   H  the actions 1.3.2 still had for granting access are gone
 * The API is faked with pre_http_request; nothing leaves the site.
 * It overwrites this plugin's settings and empties its invoice table: never run it on a real site.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['t_fail']     = 0;
$GLOBALS['t_sent']     = null;
$GLOBALS['t_invoices'] = array();
$GLOBALS['t_keys']     = array(
	'scoped-key'       => array( 'btcpay.store.cancreateinvoice:STORE2', 'btcpay.store.canviewinvoices:STORE2', 'btcpay.store.canviewstoresettings:STORE2' ),
	'unrestricted-key' => array( 'unrestricted' ),
);
function t_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['t_fail'] += $cond ? 0 : 1;
}
function t_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}
/** An invoice as the Coinsnap API returns it: amount in sats, fiatAmount converted back from sats (a float). */
function t_invoice( $id, $amount, $currency, $status, $meta ) {
	$sats = (int) round( $amount / 60000 * 100000000 );
	return array( 'id' => $id, 'status' => $status, 'additionalStatus' => null, 'amount' => $sats, 'invoiceAmount' => $amount, 'fiatAmount' => $sats / 100000000 * 60000, 'currency' => $currency, 'metadata' => $meta, 'checkoutLink' => 'https://pay.test/i/' . $id );
}
function t_visitor() {
	foreach ( array_keys( $_COOKIE ) as $name ) {
		unset( $_COOKIE[ $name ] );
	}
}

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( $args['method'] ?? 'GET' );
	if ( 'https://btc.test/api/v1/api-keys/current' === $url ) {
		$key = substr( (string) ( $args['headers']['Authorization'] ?? '' ), 6 );
		return isset( $GLOBALS['t_keys'][ $key ] ) ? t_resp( 200, array( 'permissions' => $GLOBALS['t_keys'][ $key ] ) ) : t_resp( 401, array() );
	}
	if ( 'POST' === $method && preg_match( '#/stores/[^/]+/invoices$#', $url ) ) {
		$body              = json_decode( $args['body'], true );
		$GLOBALS['t_sent'] = $body;
		$id                = 'inv' . wp_generate_password( 12, false, false );
		$GLOBALS['t_invoices'][ $id ] = t_invoice( $id, (float) $body['amount'], $body['currency'], 'New', $body['metadata'] ?? array() );
		return t_resp( 200, $GLOBALS['t_invoices'][ $id ] );
	}
	if ( 'GET' === $method && preg_match( '#/invoices/([A-Za-z0-9]+)$#', $url, $m ) ) {
		return isset( $GLOBALS['t_invoices'][ $m[1] ] ) ? t_resp( 200, $GLOBALS['t_invoices'][ $m[1] ] ) : t_resp( 400, array( 'errors' => array( array( 'message' => "Invoice doesn't exist" ) ) ) );
	}
	return new WP_Error( 'http_request_failed', 'offline test' );
}, 10, 3 );

global $wpdb;
$sec   = 'Coinsnap_Paywall_Security';
$table = $sec::table();
$sec::install();
$wpdb->query( "DELETE FROM {$table}" );
update_option( 'coinsnap_paywall_options', array( 'provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1' ) );

$paywall_id = wp_insert_post( array( 'post_type' => 'paywall-shortcode', 'post_status' => 'publish', 'post_title' => 'Wall' ) );
update_post_meta( $paywall_id, '_coinsnap_paywall_currency', 'EUR' );
update_post_meta( $paywall_id, '_coinsnap_paywall_price', '2.50' );
update_post_meta( $paywall_id, '_coinsnap_paywall_duration', '48' );
$post_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Article', 'post_content' => "Teaser part [paywall_payment id=\"$paywall_id\"] Paid part" ) );
$GLOBALS['post'] = get_post( $post_id );
setup_postdata( $GLOBALS['post'] );

// A: the browser's amount, currency, duration and return URL are ignored.
t_visitor();
$_POST = $_REQUEST = array( 'postId' => $post_id, 'amount' => '0.01', 'currency' => 'JPY', 'duration' => '99999', 'currentPage' => 'https://evil.example/' );
$link  = $sec::start_payment( $post_id );
$sent  = (array) $GLOBALS['t_sent'];
$inv   = (string) array_key_last( $GLOBALS['t_invoices'] );
$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE invoice_id = %s", $inv ), ARRAY_A );
t_ok( 'A: invoice has the paywall price and currency', '2.50' === (string) ( $sent['amount'] ?? '' ) && 'EUR' === ( $sent['currency'] ?? '' ) );
t_ok( 'A: return URL is the post, not a URL from the browser', get_permalink( $post_id ) === ( $sent['redirectUrl'] ?? '' ) && false === strpos( wp_json_encode( $sent ), 'evil.example' ) );
t_ok( 'A: access duration is the paywall setting', is_array( $row ) && '48' === (string) $row['duration_hours'] && '2.50' === $row['amount'] );
t_ok( 'A: a paywall with price 0 cannot be paid', ( update_post_meta( $paywall_id, '_coinsnap_paywall_price', '0' ) || true ) && null === $sec::start_payment( $post_id ) );
update_post_meta( $paywall_id, '_coinsnap_paywall_price', '2.50' );
$_POST = $_REQUEST = array();

// B + C: access only after the API says this invoice is Settled for the full amount.
$state = $sec::refresh_access( $post_id );
t_ok( 'B: New invoice gives no access', false === $state['paid'] && ! $sec::has_access( $post_id ) );
t_ok( 'C: status reply holds only paid and pending', array( 'paid', 'pending' ) === array_keys( $state ) && true === $state['pending'] );
$locked = apply_filters( 'the_content', get_post( $post_id )->post_content );
t_ok( 'B: locked page shows teaser and button, not the paid part', false !== strpos( $locked, 'Teaser part' ) && false !== strpos( $locked, 'paywall-payment-button' ) && false === strpos( $locked, 'Paid part' ) );
t_ok( 'D: no PHP session is started', PHP_SESSION_ACTIVE !== session_status() );
$GLOBALS['t_invoices'][ $inv ] = t_invoice( $inv, 0.01, 'EUR', 'Settled', $GLOBALS['t_invoices'][ $inv ]['metadata'] );
t_ok( 'B: Settled for a smaller amount gives no access', false === $sec::refresh_access( $post_id )['paid'] && ! $sec::has_access( $post_id ) );

$link2 = $sec::start_payment( $post_id ); // the visitor tries again
$inv2  = (string) array_key_last( $GLOBALS['t_invoices'] );
$GLOBALS['t_invoices'][ $inv2 ]['status'] = 'Settled';
$token = $_COOKIE[ $sec::TOKEN_COOKIE ] ?? '';
t_ok( 'B: Settled for the full amount gives access', is_string( $link2 ) && true === $sec::refresh_access( $post_id )['paid'] && $sec::has_access( $post_id ) );
$open = apply_filters( 'the_content', get_post( $post_id )->post_content );
t_ok( 'B: unlocked page shows the paid part without the paywall', false !== strpos( $open, 'Paid part' ) && false === strpos( $open, 'paywall-payment-button' ) && false === strpos( $open, '[paywall_payment' ) );
$expires = strtotime( (string) $wpdb->get_var( $wpdb->prepare( "SELECT access_expires FROM {$table} WHERE invoice_id = %s", $inv2 ) ) . ' UTC' );
t_ok( 'A: access lasts the paywall duration (48 hours)', abs( $expires - time() - 48 * HOUR_IN_SECONDS ) < 120 );

// D: another visitor is not unlocked by this payment, with or without the old session cookie.
t_visitor();
$_COOKIE['PHPSESSID'] = '0';
t_ok( 'D: another visitor has no access', ! $sec::has_access( $post_id ) && false === $sec::refresh_access( $post_id )['paid'] );
$_COOKIE[ $sec::TOKEN_COOKIE ] = str_repeat( 'a', 64 );
t_ok( 'D: a made-up token has no access', ! $sec::has_access( $post_id ) );
$_COOKIE[ $sec::TOKEN_COOKIE ] = $token;
t_ok( 'D: the visitor who paid keeps access', $sec::has_access( $post_id ) );

// E: payments started before the update. 1.3.2 wrote post_id as a number, 1.3.1 as a string.
update_option( $sec::UPGRADED_AT, time(), false );
$old_meta = array( 'type' => 'Coinsnap Bitcoin Paywall', 'orderId' => 'CS-20261201-0001' );
foreach ( array( '1.3.2' => array( 'invoice_id' => 'old132', 'post_id' => $post_id ), '1.3.1' => array( 'invoice_id' => 'old131', 'post_id' => (string) $post_id ) ) as $version => $cookie ) {
	$id                            = $cookie['invoice_id'];
	$GLOBALS['t_invoices'][ $id ] = t_invoice( $id, 2.50, 'EUR', 'New', $old_meta );
	t_visitor();
	$_COOKIE[ 'coinsnap_initiated_' . $post_id ] = wp_slash( wp_json_encode( $cookie ) );
	$open = $sec::refresh_access( $post_id );
	t_ok( "E: $version cookie, invoice not paid: no access, cookie kept for the next check", false === $open['paid'] && true === $open['pending'] && isset( $_COOKIE[ 'coinsnap_initiated_' . $post_id ] ) );
	$GLOBALS['t_invoices'][ $id ]['status'] = 'Settled';
	t_ok( "E: $version cookie, invoice Settled in full: access", true === $sec::refresh_access( $post_id )['paid'] && $sec::has_access( $post_id ) );
	t_visitor();
	$_COOKIE[ 'coinsnap_initiated_' . $post_id ] = wp_slash( wp_json_encode( $cookie ) );
	t_ok( "E: $version invoice unlocks one visitor only", false === $sec::refresh_access( $post_id )['paid'] );
}
$cases = array(
	'underpaid old invoice (0.01 EUR)'      => t_invoice( 'oldcheap', 0.01, 'EUR', 'Settled', $old_meta ),
	'old invoice in another currency'       => t_invoice( 'oldjpy', 2.50, 'JPY', 'Settled', $old_meta ),
	'invoice of another plugin on the store' => t_invoice( 'oldother', 2.50, 'EUR', 'Settled', array( 'type' => 'Something else' ) ),
);
foreach ( $cases as $name => $invoice ) {
	$GLOBALS['t_invoices'][ $invoice['id'] ] = $invoice;
	t_visitor();
	$_COOKIE[ 'coinsnap_initiated_' . $post_id ] = wp_slash( wp_json_encode( array( 'invoice_id' => $invoice['id'], 'post_id' => $post_id ) ) );
	t_ok( "E: $name is refused and its cookie dropped", false === $sec::refresh_access( $post_id )['paid'] && ! $sec::has_access( $post_id ) && ! isset( $_COOKIE[ 'coinsnap_initiated_' . $post_id ] ) );
}
$GLOBALS['t_invoices']['oldlate'] = t_invoice( 'oldlate', 2.50, 'EUR', 'Settled', $old_meta );
update_option( $sec::UPGRADED_AT, time() - 2 * DAY_IN_SECONDS, false );
t_visitor();
$_COOKIE[ 'coinsnap_initiated_' . $post_id ] = wp_slash( wp_json_encode( array( 'invoice_id' => 'oldlate', 'post_id' => $post_id ) ) );
t_ok( 'E: more than a day after the update an old cookie is refused', false === $sec::refresh_access( $post_id )['paid'] );
update_option( $sec::UPGRADED_AT, time(), false );

// F: BTCPay Server connect callback: no fatal error, the key is saved only with a valid state and a one-store key.
update_option( 'coinsnap_paywall_options', array( 'provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1', 'btcpay_url' => 'https://btc.test' ) );
$ok = $sec::btcpay_callback( $sec::btcpay_start_state(), 'scoped-key' );
$o  = (array) get_option( 'coinsnap_paywall_options' );
t_ok( 'F: callback saves the key and store BTCPay reports', true === $ok && 'scoped-key' === ( $o['btcpay_api_key'] ?? '' ) && 'STORE2' === ( $o['btcpay_store_id'] ?? '' ) && 'btcpay' === ( $o['provider'] ?? '' ) );
t_ok( 'F: callback without a valid state changes nothing', false === $sec::btcpay_callback( 'made-up', 'unrestricted-key' ) && 'scoped-key' === ( get_option( 'coinsnap_paywall_options' )['btcpay_api_key'] ?? '' ) );
t_ok( 'F: an unrestricted key is refused', false === $sec::btcpay_callback( $sec::btcpay_start_state(), 'unrestricted-key' ) && 'scoped-key' === ( get_option( 'coinsnap_paywall_options' )['btcpay_api_key'] ?? '' ) );

// G: texts and plugin header.
$main   = dirname( __DIR__ ) . '/coinsnap-paywall.php';
$source = '';
foreach ( array_merge( array( $main ), glob( dirname( __DIR__ ) . '/includes/*.php' ), glob( dirname( __DIR__ ) . '/assets/js/*.js' ) ) as $file ) {
	$source .= file_get_contents( $file );
}
$header = get_file_data( $main, array( 'Version' => 'Version', 'Network' => 'Network' ) );
t_ok( 'G: no text names another plugin ("Bitcoin Voting")', false === stripos( $source, 'Bitcoin Voting' ) );
t_ok( 'G: plugin is not limited to network-wide activation', '' === $header['Network'] );
t_ok( 'G: header version and constant agree', COINSNAP_PAYWALL_VERSION === $header['Version'] );

// H: nothing public can grant access or read an invoice.
$gone = array( 'check_invoice_status', 'coinsnap_paywall_grant_access' );
$left = array();
foreach ( $gone as $action ) {
	foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
		if ( has_action( $prefix . $action ) ) {
			$left[] = $prefix . $action;
		}
	}
}
t_ok( 'H: check_invoice_status and coinsnap_paywall_grant_access are not registered', array() === $left );
$public = array();
foreach ( array_keys( $GLOBALS['wp_filter'] ) as $hook ) {
	if ( 0 === strpos( $hook, 'wp_ajax_nopriv_' ) && false !== strpos( $hook, 'coinsnap' ) ) {
		$public[] = substr( $hook, 15 );
	}
}
sort( $public );
t_ok( 'H: public actions are start payment and status check only', array( 'coinsnap_create_invoice', 'coinsnap_paywall_check_access', 'coinsnap_paywall_create_invoice' ) === $public );
t_ok( 'H: no session, access or invoice dump in the browser script', 0 === preg_match( '/grant_access|check_invoice_status|data-price|data-duration|document\.cookie/', (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/paywall.js' ) ) );

wp_reset_postdata();
echo $GLOBALS['t_fail'] ? $GLOBALS['t_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['t_fail'] ) {
	exit( 1 );
}
