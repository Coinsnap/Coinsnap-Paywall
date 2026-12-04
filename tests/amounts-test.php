<?php
/**
 * What a payment sends to Coinsnap and BTCPay Server through the bundled coinsnap-core, and the amount checks
 * (plain PHP: WordPress stubs, fake HTTP, the real core in vendor/):
 *   php tests/amounts-test.php            (then, in a separate process: php tests/amounts-test.php --legacy)
 *
 * Core's create_invoice() takes whole sats for SATS and the amount x 100 for every other currency, and has no
 * fractional BTC. The amount must reach the provider as 1.3.3 sent it (not 100 times bigger or smaller); a BTC
 * price is invoiced as the same amount in SATS. Also: the return URL is the post, no buyer data, the referral
 * code, the metadata keys of 1.3.3 and no core keys added, a refused invoice records nothing, and with a core copy
 * that cannot take payments (another plugin's core 1.0.0 loaded first, --legacy) no request is made.
 */
// phpcs:ignoreFile -- test.
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
$legacy = in_array( '--legacy', $argv, true );
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['posts']    = array();
$GLOBALS['meta']     = array();
$GLOBALS['requests'] = array();
$GLOBALS['reply']    = null; // null: accept; array( code, body ): answer this to the create call.

class WP_Post {
	public $ID; public $post_type; public $post_title; public $post_status = 'publish'; public $post_content = ''; public $post_password = '';
	public function __construct( $id, $type, $title, $content = '' ) { $this->ID = $id; $this->post_type = $type; $this->post_title = $title; $this->post_content = $content; }
}
class T_Wpdb {
	public $prefix = 'wp_'; public $last_error = ''; public $rows = array(); public $rows_affected = 0;
	public function insert( $t, $row, $f = null ) { $this->rows[ $t ][] = $row; return 1; }
	public function prepare( $q, ...$a ) { return $q; }
	public function get_var( $q ) { return null; }
	public function query( $q ) { return 0; }
}
$GLOBALS['wpdb'] = new T_Wpdb();
function absint( $v ) { return abs( (int) $v ); }
function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function get_post_field( $field, $id, $ctx = 'display' ) { $p = get_post( $id ); return $p ? $p->$field : ''; }
function get_permalink( $id ) { return 'https://shop.test/post-' . (int) $id . '/'; }
function is_post_publicly_viewable( $p ) { return 'publish' === $p->post_status; }
function post_password_required( $p ) { return '' !== $p->post_password; }
function get_shortcode_regex( $tags ) {
	$t = implode( '|', array_map( 'preg_quote', $tags ) );
	return '\\[(\\[?)(' . $t . ')(?![\\w-])([^\\]\\/]*(?:\\/(?!\\])[^\\]\\/]*)*?)(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)';
}
function shortcode_parse_atts( $text ) {
	$atts = array();
	if ( preg_match_all( '/(\w+)\s*=\s*"([^"]*)"|(\w+)\s*=\s*\'([^\']*)\'|(\w+)\s*=\s*([^\s\'"]+)/', (string) $text, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $x ) {
			if ( '' !== $x[1] ) { $atts[ strtolower( $x[1] ) ] = $x[2]; }
			elseif ( '' !== ( $x[3] ?? '' ) ) { $atts[ strtolower( $x[3] ) ] = $x[4]; }
			else { $atts[ strtolower( $x[5] ) ] = $x[6]; }
		}
	}
	return $atts;
}
function wp_remote_request( $url, $args ) {
	$GLOBALS['requests'][] = array( 'url' => $url, 'method' => $args['method'], 'headers' => array_keys( (array) ( $args['headers'] ?? array() ) ), 'raw' => (string) ( $args['body'] ?? '' ), 'body' => json_decode( (string) ( $args['body'] ?? '' ), true ) );
	if ( null !== $GLOBALS['reply'] ) {
		return array( 'response' => array( 'code' => $GLOBALS['reply'][0] ), 'body' => json_encode( $GLOBALS['reply'][1] ) );
	}
	$n = count( $GLOBALS['requests'] );
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'id' => 'inv' . $n, 'checkoutLink' => 'https://pay.test/i/inv' . $n ) ) );
}

$GLOBALS['stub_legacy_core'] = $legacy;
$GLOBALS['options']['coinsnap_paywall_options'] = array(
	'payment_provider' => 'coinsnap', 'coinsnap_store_id' => 'STORECS', 'coinsnap_api_key' => 'amounts-key-cs',
	'btcpay_host' => 'https://btcpay.amounts.test', 'btcpay_api_key' => 'amounts-key-btc', 'btcpay_store_id' => 'STOREBTC',
);
require __DIR__ . '/core-stubs.php';
require dirname( __DIR__ ) . '/includes/class-coinsnap-paywall-security.php';

$pass = 0;
$fail = 0;
$ok   = function ( $c, $label, $detail = '' ) use ( &$pass, &$fail ) {
	echo ( $c ? 'PASS ' : 'FAIL ' ) . $label . ( ! $c && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	$c ? $pass++ : $fail++;
};
$n = 100;
/** A paywall (price, currency) on a post; returns the post ID. */
$paywall = function ( $price, $currency, $title = 'Amounts article' ) use ( &$n ) {
	$pw = ++$n;
	$post = ++$n;
	$GLOBALS['posts'][ $pw ]   = new WP_Post( $pw, 'paywall-shortcode', 'Amounts wall' );
	$GLOBALS['posts'][ $post ] = new WP_Post( $post, 'post', $title, 'Teaser [paywall_payment id="' . $pw . '"] paid' );
	$GLOBALS['meta'][ $pw ]    = array( '_coinsnap_paywall_price' => $price, '_coinsnap_paywall_currency' => $currency, '_coinsnap_paywall_duration' => '24' );
	return array( $post, $pw );
};
$provider = function ( $p ) {
	$GLOBALS['options']['coinsnap_paywall_options']['payment_provider'] = $p;
};
/** Start a payment; returns [ link, request body or null, request, plugin row or null, core row or null ]. */
$start = function ( $post ) {
	$GLOBALS['requests'] = array();
	$GLOBALS['wpdb']->rows = array();
	$link = Coinsnap_Paywall_Security::start_payment( $post );
	$req  = $GLOBALS['requests'][0] ?? null;
	return array( $link, $req['body'] ?? null, $req, $GLOBALS['wpdb']->rows['wp_coinsnap_paywall_invoices'][0] ?? null, $GLOBALS['wpdb']->rows['wp_coinsnap_paywall_payments'][0] ?? null );
};

if ( $legacy ) {
	$ok( ! coinsnap_paywall_core_ok(), 'legacy: with core 1.0.0 running, coinsnap_paywall_core_ok() is false' );
	list( $post ) = $paywall( '2.5', 'EUR' );
	list( $link, $body, $req ) = $start( $post );
	$ok( null === $link && null === $req, 'legacy: start_payment() answers null and sends no request' );
	echo "$pass passed, $fail failed\n";
	exit( $fail ? 1 : 0 );
}

$ok( coinsnap_paywall_core_ok(), 'core 1.3.0 runs: coinsnap_paywall_core_ok() is true' );

// Pure functions.
$ok( array( 'core' => 50, 'currency' => 'EUR', 'amount' => '0.50' ) === Coinsnap_Paywall_Security::invoice_amount( '0.5', 'EUR' ), 'invoice_amount: 0.50 EUR -> core 50 (cents), row "0.50"' );
$ok( array( 'core' => 10000, 'currency' => 'JPY', 'amount' => '100' ) === Coinsnap_Paywall_Security::invoice_amount( '100', 'JPY' ), 'invoice_amount: 100 JPY -> core 10000 (core divides by 100), row "100"' );
$ok( array( 'core' => 500, 'currency' => 'SATS', 'amount' => '500' ) === Coinsnap_Paywall_Security::invoice_amount( '500', 'SATS' ), 'invoice_amount: 500 SATS -> core 500, row "500"' );
$ok( array( 'core' => 1000, 'currency' => 'SATS', 'amount' => '1000' ) === Coinsnap_Paywall_Security::invoice_amount( '1.0E-5', 'BTC' ), 'invoice_amount: 0.00001 BTC (saved as 1.0E-5) -> 1000 SATS' );
$ok( null === Coinsnap_Paywall_Security::invoice_amount( '0', 'EUR' ) && null === Coinsnap_Paywall_Security::invoice_amount( 'x', 'EUR' ), 'invoice_amount: 0 or not a number -> nothing to invoice' );
$inv = array( 'status' => 'Settled', 'currency' => 'EUR', 'invoiceAmount' => 2.5, 'fiatAmount' => 2.4 );
$ok( Coinsnap_Paywall_Security::invoice_pays( $inv, '2.50', 'EUR', false ), 'invoice_pays: Coinsnap reads invoiceAmount (2.5 = 2.50)' );
$ok( ! Coinsnap_Paywall_Security::invoice_pays( array( 'invoiceAmount' => 2.4 ) + $inv, '2.50', 'EUR', false ), 'invoice_pays: 2.40 for 2.50 is refused' );
$ok( Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'currency' => 'EUR', 'fiatAmount' => '2.50' ), '2.50', 'EUR', false ), 'invoice_pays: without invoiceAmount, fiatAmount is read' );
$ok( ! Coinsnap_Paywall_Security::invoice_pays( array( 'currency' => 'USD' ) + $inv, '2.50', 'EUR', false ), 'invoice_pays: another currency is refused' );
$ok( ! Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'additionalStatus' => 'Marked', 'currency' => 'EUR', 'amount' => '2.50' ), '2.50', 'EUR', true ), 'invoice_pays: BTCPay Marked is refused' );
$ok( Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'additionalStatus' => 'None', 'currency' => 'EUR', 'amount' => '2.5' ), '2.50', 'EUR', true ), 'invoice_pays: BTCPay reads amount' );
$ok( ! Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Expired' ) + $inv, '2.50', 'EUR', false ), 'invoice_pays: only Settled' );
$ok( Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'currency' => 'SATS', 'invoiceAmount' => 1000 ), '1000', 'SATS', false ), 'invoice_pays: 1000 SATS' );
// Coinsnap SATS: either documented field holding the recorded sats exactly is accepted (1.3.3 read `amount`).
$ok( Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'currency' => 'SATS', 'amount' => 1000 ), '1000', 'SATS', false ), 'invoice_pays: Coinsnap SATS, only `amount` holds the sats: accepted' );
$ok( Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'currency' => 'SATS', 'amount' => 1000, 'invoiceAmount' => 0.00001 ), '1000', 'SATS', false ), 'invoice_pays: Coinsnap SATS, `invoiceAmount` in BTC but `amount` the sats: accepted' );
$ok( Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'currency' => 'SATS', 'amount' => 5, 'invoiceAmount' => '1000' ), '1000', 'SATS', false ), 'invoice_pays: Coinsnap SATS, only `invoiceAmount` holds the sats: accepted' );
$ok( ! Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'currency' => 'SATS', 'amount' => 999, 'invoiceAmount' => 1001 ), '1000', 'SATS', false ), 'invoice_pays: Coinsnap SATS, neither field exactly 1000: refused' );
$ok( ! Coinsnap_Paywall_Security::invoice_pays( array( 'status' => 'Settled', 'currency' => 'EUR', 'amount' => 1000, 'invoiceAmount' => 1000 ), '1000', 'SATS', false ), 'invoice_pays: Coinsnap SATS row, invoice in EUR: refused' );

// What reaches each provider.
$cases = array(
	array( 'coinsnap', '0.5', 'EUR', 0.5, 'EUR', '0.50' ),
	array( 'coinsnap', '100', 'JPY', 100, 'JPY', '100' ),
	array( 'coinsnap', '500', 'SATS', 500, 'SATS', '500' ),
	array( 'coinsnap', '1.0E-5', 'BTC', 1000, 'SATS', '1000' ),
	array( 'btcpay', '0.5', 'EUR', '0.5', 'EUR', '0.50' ),
	array( 'btcpay', '100', 'JPY', '100', 'JPY', '100' ),
	array( 'btcpay', '500', 'SATS', '500', 'SATS', '500' ),
	array( 'btcpay', '1.0E-5', 'BTC', '1000', 'SATS', '1000' ),
);
foreach ( $cases as $c ) {
	list( $prov, $price, $cur, $want, $want_cur, $row_amount ) = $c;
	$provider( $prov );
	list( $post, $pw ) = $paywall( $price, $cur );
	list( $link, $body, $req, $row, $core_row ) = $start( $post );
	$label = "$prov: paywall $price $cur";
	$ok( is_string( $link ) && is_array( $body ), "$label: invoice created" );
	$ok( $want === ( $body['amount'] ?? null ) && $want_cur === ( $body['currency'] ?? null ), "$label: body amount " . var_export( $want, true ) . ", currency $want_cur", json_encode( array( $body['amount'] ?? null, $body['currency'] ?? null ) ) );
	$ok( is_array( $row ) && $row_amount === $row['amount'] && $want_cur === $row['currency'] && $prov === $row['provider'] && 'pending' === $row['status'], "$label: plugin row amount \"$row_amount\" $want_cur, pending", json_encode( $row ) );
	$ok( is_array( $core_row ) && 'unpaid' === $core_row['payment_status'] && $pw === $core_row['source_id'] && (float) $row_amount === $core_row['amount'] && $want_cur === $core_row['currency'], "$label: core row unpaid, source = paywall, same amount and currency", json_encode( $core_row ) );
	$rec = $GLOBALS['options'][ 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|' . ( $row['invoice_id'] ?? '' ) ) ] ?? null;
	$ok( is_array( $rec ) && $want_cur === $rec['currency'] && abs( (float) $rec['amount'] - (float) $row_amount ) < 1e-9, "$label: core's amount record is the invoiced amount", json_encode( $rec ) );
	$m = $body['metadata'] ?? array();
	$ok( 'Coinsnap Bitcoin Paywall' === ( $m['type'] ?? '' ) && (string) $pw === ( $m['paywallId'] ?? '' ) && (string) $post === ( $m['postId'] ?? '' ), "$label: metadata type, paywallId, postId as 1.3.3" );
	$ok( 1 === preg_match( '/^paywall-' . $pw . '-' . $post . '-[0-9a-f]{12}$/', (string) ( $m['orderId'] ?? '' ) ), "$label: metadata.orderId paywall-<paywall>-<post>-<12 hex>" );
	$ok( ! array_key_exists( 'form_id', $m ) && ! array_key_exists( 'orderNumber', $m ) && ! isset( $m['buyerEmail'] ) && ! isset( $m['buyerName'] ) && ! isset( $m['customerName'] ) && ! isset( $body['buyerEmail'] ), "$label: no core-added form_id/orderNumber, no buyer data", json_encode( array_keys( $m ) ) );
	$li_price = Coinsnap_Paywall_Security::normalize_amount( $price, $cur );
	$ok( 1 === count( $m['lineItems'] ?? array() ) && $li_price === ( $m['lineItems'][0]['price'] ?? null ) && $li_price === ( $m['lineItems'][0]['total'] ?? null ) && $cur === ( $m['lineItems'][0]['currency'] ?? '' ), "$label: lineItems describe the paywall's own price ($li_price) and currency ($cur)" );
	$ok( false === strpos( $req['raw'], 'amounts-key' ), "$label: no API key in the body" );
	if ( 'coinsnap' === $prov ) {
		$ok( ( $m['orderId'] ?? '' ) === ( $body['orderId'] ?? null ), "$label: top-level orderId = metadata.orderId" );
		$ok( 'D72896' === ( $body['referralCode'] ?? '' ), "$label: referralCode D72896" );
		$ok( get_permalink( $post ) === ( $body['redirectUrl'] ?? '' ) && true === ( $body['redirectAutomatically'] ?? null ), "$label: redirectUrl = the post, redirectAutomatically" );
		$ok( 'https://app.coinsnap.io/api/v1/stores/STORECS/invoices' === $req['url'], "$label: POST to Coinsnap's v1 invoices endpoint" );
	} else {
		$ok( ! isset( $body['orderId'] ), "$label: no top-level orderId on BTCPay (Greenfield reads metadata.orderId)" );
		$ok( get_permalink( $post ) === ( $body['checkout']['redirectURL'] ?? '' ) && true === ( $body['checkout']['redirectAutomatically'] ?? null ), "$label: checkout.redirectURL = the post" );
		$ok( 'https://btcpay.amounts.test/api/v1/stores/STOREBTC/invoices' === $req['url'], "$label: POST to the BTCPay invoices endpoint" );
	}
}

// Refused.
$provider( 'coinsnap' );
list( $post ) = $paywall( '2.5', 'EUR' );
$GLOBALS['reply'] = array( 400, array( 'message' => 'Amount is below the minimum.' ) );
list( $link, $body, $req, $row, $core_row ) = $start( $post );
$GLOBALS['reply'] = null;
$ok( null === $link && null === $row && null === $core_row && 1 === count( $GLOBALS['requests'] ), 'refused by Coinsnap (400): no link, no row, one request (no legacy retry)' );
// Not configured.
$GLOBALS['options']['coinsnap_paywall_options']['coinsnap_api_key'] = '';
list( $link, $body, $req ) = $start( $post );
$ok( null === $link && null === $req, 'not configured: no request, no link' );
$GLOBALS['options']['coinsnap_paywall_options']['coinsnap_api_key'] = 'amounts-key-cs';
// A post without a valid paywall, a password-protected post, a price of 0.
list( $post0 ) = $paywall( '0', 'EUR' );
list( $link, $body, $req ) = $start( $post0 );
$ok( null === $link && null === $req, 'price 0: no request' );
list( $postp ) = $paywall( '2.5', 'EUR' );
$GLOBALS['posts'][ $postp ]->post_password = 'x';
list( $link, $body, $req ) = $start( $postp );
$ok( null === $link && null === $req, 'password-protected post: no request' );

echo "$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
