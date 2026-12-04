<?php
/**
 * Paywall parity test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-paywall/tests/parity-test.php
 *
 * tests/fixtures/invoice-body-before.json records what Coinsnap Bitcoin Paywall 1.3.3 does today, for
 * Coinsnap and BTCPay Server, for a paywall in every currency kind (EUR with cents, JPY without, SATS,
 * BTC) and for the options that change what is sent (duration, empty titles and the defaults):
 *   1. starting a payment: the public AJAX actions coinsnap_paywall_create_invoice and its old name
 *      coinsnap_create_invoice; the provider request (method, URL path, header NAMES, decoded body),
 *      the JSON returned to the browser, the access cookie set on the response (name and attributes,
 *      never its value) and the new row in {prefix}coinsnap_paywall_invoices;
 *   2. confirming it: the public AJAX action coinsnap_paywall_check_access for that visitor, with the
 *      provider answering Settled (right amount and ids), Settled with a wrong amount, a wrong currency,
 *      another post's or paywall's ids, BTCPay Settled + Marked, New, Expired, unknown invoice, HTTP 500
 *      and a network error, and Settled asked again after access was granted; the provider request(s),
 *      the browser JSON, the row afterwards (status, duration_hours, amount, currency, provider and
 *      access_expires relative to now; never the token hash) and whether the visitor can read the post.
 * For every recorded case this test creates the same paywall (post type paywall-shortcode and its post
 * meta) and post, sends the same requests and compares. It FAILS when:
 *   - a recorded value differs at any depth (metadata or top level), or its type differs: string stays
 *     string, number stays number, list stays list, bool stays bool. An int and a float compare equal
 *     when their values are equal (48 == 48.0); a numeric string never equals a number ("2.50" != 2.5);
 *   - a recorded key is missing from a provider request body or a browser JSON, or a key appears that
 *     is neither recorded nor in $allowed_new_keys; the differences of the move to coinsnap-core are a named
 *     list below ("THE OTHER ACCEPTED DIFFERENCES"), each printed as INFO when used;
 *   - a recorded header NAME is not sent (case-insensitive; an extra header name is INFO only; header
 *     values are never recorded or printed);
 *   - the method or URL path differs, or the number of provider requests differs: no request where one
 *     was recorded, or one where none was recorded (for example a provider call while the answer
 *     should come from the saved row, or during the page view);
 *   - two fields recorded with the same placeholder hold different actual values within one case
 *     (checked on the actual values, before anything is normalised);
 *   - a recorded cookie is not set or one of its attributes differs (lifetime +/- 10 s), or an
 *     unrecorded cookie is set;
 *   - the access outcome differs: the row (missing, status, duration, amount, currency, provider, a
 *     recorded column missing; a new column is INFO only), access_expires (set by this step, unchanged,
 *     or empty, as recorded) or whether the paid part of the post is shown.
 * It never passes on nothing: an unreadable or empty fixture, a case or step without a recording, a
 * missing capture of the site's request, an empty browser JSON, or a run that compared no provider
 * request at all is a failure.
 *
 * How the actions are driven, and why. The plugin reads its input with filter_input( INPUT_POST, ... ),
 * which only sees a real HTTP request: calling the hooked callbacks inside wp eval-file (with output
 * buffering and a throwing wp_die handler) would give them post ID 0. So this test sends real HTTP POST
 * requests to admin_url( 'admin-ajax.php' ), as paywall.js does, logged out, with the visitor's cookie,
 * and reads the post page over HTTP for the access outcome. That works for today's code and for code
 * that is restructured behind the same public actions. The provider is faked in the SAME process as
 * the plugin code it captures: for the run, the test writes a small loader into wp-content/mu-plugins
 * (parity-test-loader-<random>.php) that loads THIS file in the site's request, but only for requests
 * carrying this run's random key in the X-Parity-Key header. There, parity_server() configures the
 * plugin (parity_configure()), records every outgoing request with a pre_http_request filter at the
 * last priority (so it answers even when another fake is installed) and answers with the canned
 * replies below; the recording goes to wp-content/uploads/parity-test-<random>/. Nothing leaves the
 * site. The loader, that folder and the posts the test creates are deleted at the end; invoice rows
 * the plugin wrote stay (the test only reads the plugin's table). wp-content/mu-plugins and the
 * uploads folder must be writable by the user running wp-cli, and the site URL must be reachable from
 * where wp-cli runs.
 *
 * THROWAWAY TEST SITES ONLY. Because it writes a file into wp-content/mu-plugins and posts into the
 * site, the test refuses to run unless the site is marked as a throwaway test site: the environment
 * variable COINSNAP_PAYWALL_TEST_SITE=1 (e.g. `docker run -e COINSNAP_PAYWALL_TEST_SITE=1 ... wp eval-file`)
 * or define( 'COINSNAP_PAYWALL_TEST_SITE', true ) in that site's wp-config.php. It also runs only under
 * wp-cli. The loader is created only if no file of that name exists (never overwritten), and the
 * loader and the capture folder this run created are removed on every exit: normal end, a failed check
 * (exit 1), a PHP error or exception, and Ctrl-C / SIGTERM where the pcntl extension is available. Where it
 * is not (the official wordpress:cli image has no pcntl) and after SIGKILL, the loader removes itself and its
 * capture folder on the first site request after PARITY_LOADER_TTL (one hour), and until then does nothing
 * for a request without the run's random key.
 *
 * Plugin settings are made in ONE place, parity_configure() below (in the site's request, through a
 * pre_option filter; nothing is written). Whether the visitor can read the post is asked in ONE place,
 * parity_has_access(). Nothing else in this file reads or writes options.
 *
 * Another recording can be compared with PARITY_FIXTURE=/path/to/file.json.
 */
if ( ! defined( 'ABSPATH' ) || ( PHP_SAPI !== 'cli' && ! defined( 'PARITY_SERVER_KEY' ) ) ) {
	exit; // wp-cli, or a request of this run's own loader (see the header)
}

/*
 * Test credentials (not real). Coinsnap uses the plugin's fixed API address; BTCPay a host that does
 * not exist.
 */
const PARITY_CREDENTIALS = array(
	'coinsnap' => array( 'host' => 'app.coinsnap.io', 'store_id' => 'PARITYSTORECS', 'api_key' => 'parity-key-coinsnap' ),
	'btcpay'   => array( 'host' => 'btcpay.parity.test', 'store_id' => 'PARITYSTOREBTC', 'api_key' => 'parity-key-btcpay' ),
);

/** The word that appears in a test post only after the [paywall_payment] shortcode. */
const PARITY_PAID_MARKER = 'PARITYPAIDPARTMARKER';

/**
 * THE ONE PLACE that configures the plugin for a provider. Adapt this function, and only this one, when
 * the settings change (the migration renames 'provider' -> 'payment_provider' and 'btcpay_url' ->
 * 'btcpay_host' inside coinsnap_paywall_options). Runs in the site's request (parity_server()); the
 * settings are supplied through a pre_option filter and never written.
 */
function parity_configure( string $provider ): void {
	$c = PARITY_CREDENTIALS;
	// coinsnap-core's names (the update renamed 1.3.3's provider -> payment_provider, btcpay_url -> btcpay_host).
	$GLOBALS['parity_settings'] = array(
		'payment_provider'  => $provider,
		'coinsnap_store_id' => $c['coinsnap']['store_id'],
		'coinsnap_api_key'  => $c['coinsnap']['api_key'],
		'btcpay_host'       => 'https://' . $c['btcpay']['host'],
		'btcpay_store_id'   => $c['btcpay']['store_id'],
		'btcpay_api_key'    => $c['btcpay']['api_key'],
	);
	add_filter( 'pre_option_coinsnap_paywall_options', function () {
		return $GLOBALS['parity_settings'];
	} );
}

/**
 * THE ONE PLACE that asks whether the current visitor may read a post. Today the shortcode does not decide
 * this: the plugin's the_content filter (CoinsnapPaywall::restrict_page_content) cuts the post at
 * [paywall_payment] unless the internal static Coinsnap_Paywall_Security::has_access() finds a paid row
 * for the visitor's token. This test does not call that method; it reads the post page as the visitor
 * (over HTTP, with the visitor's cookie) and looks for the paid part. Access = the paid marker is shown;
 * no access = the paywall button is shown and the marker is not. Anything else fails the step.
 */
function parity_has_access( int $post_id ): bool {
	$r    = parity_http( 'GET', (string) get_permalink( $post_id ), array(), array( 'answer' => '' ) );
	$html = is_array( $r ) ? (string) wp_remote_retrieve_body( $r['response'] ) : '';
	$code = is_array( $r ) ? (int) wp_remote_retrieve_response_code( $r['response'] ) : 0;
	$open = false !== strpos( $html, PARITY_PAID_MARKER );
	if ( 200 !== $code || ( ! $open && false === strpos( $html, 'paywall-payment-button' ) ) ) {
		$GLOBALS['parity_page_problems'][] = "post page did not render as locked or open (HTTP $code)";
	}
	$requests = is_array( $r ) ? $r['capture'] : null;
	if ( null === $requests ) {
		$GLOBALS['parity_page_problems'][] = 'post page: no capture of the site request';
	} elseif ( $requests['provider'] ) {
		$GLOBALS['parity_page_problems'][] = 'post page: provider request(s) sent while showing the post: ' . implode( ', ', array_map( 'parity_describe', $requests['provider'] ) );
	}
	return $open;
}

/*
 * Keys that may be new after the migration: 'path' => 'one-line reason'. Paths: 'body.<dotted path>'
 * for any provider request body (e.g. 'body.metadata.someKey'), 'response.<dotted path>' for the JSON
 * returned to the browser (e.g. 'response.data.someKey'), 'cookie.<name>' for a new cookie.
 * Started empty (1.3.3); every entry is a difference listed in the pull request that moved the plugin to coinsnap-core.
 */
$allowed_new_keys = array(
	// An entry is a reason, or array( reason, the exact value allowed, the provider it is allowed for ).
	'body.checkout' => array( 'coinsnap-core sends Coinsnap checkout.defaultPaymentMethod = LightningNetwork (BTCPay already had checkout)', array( 'defaultPaymentMethod' => 'LightningNetwork' ), 'coinsnap' ),
);

/*
 * THE OTHER ACCEPTED DIFFERENCES of the move to coinsnap-core, each named, with its reason, and as narrow as it can be.
 * Each one is printed as INFO when it is used. Nothing else may differ. The recording itself is never edited.
 *
 * 1. Amount as core sends it ($accepted_numeric): the same number, written differently. Coinsnap gets a JSON number
 *    (2.5, 500, 2100) where 1.3.3 sent a string ("2.50", "500", "2100"); BTCPay gets core's string (string) of the
 *    number ("2.5" where 1.3.3 sent "2.50"). Accepted only when both are numbers of equal value.
 * 2. BTC is invoiced in SATS ($accepted_btc_in_sats): core has no fractional BTC. For a paywall priced in BTC the
 *    recording's invoice currency BTC is read as SATS and its amount x 100 000 000 (0.00001 BTC = 1000 SATS), in the
 *    request body and in the plugin's row. lineItems keep the paywall's own price and currency (unchanged).
 * 3. Missing keys ($accepted_missing): BTCPay no longer gets the top-level orderId; BTCPay's Greenfield API has no such
 *    field and reads metadata.orderId, which is still sent with the same value.
 * 4. Missing header names ($accepted_missing_headers): core sends no Accept header to BTCPay Server (it answers JSON
 *    either way); Authorization and Content-Type stay.
 * 5. Extra requests ($accepted_extra_requests): core's Coinsnap provider asks the legacy path
 *    GET /api/stores/{id}/invoices/{id} after the v1 path answered an error, an unknown invoice or nothing; the result
 *    is the same (pending on an error, closed for an unknown invoice).
 */
$accepted_numeric         = array(
	'coinsnap' => array( 'body.amount' => 'core writes the Coinsnap amount as a JSON number' ),
	'btcpay'   => array( 'body.amount' => 'core writes the BTCPay amount as (string) of a number ("2.5" for "2.50")' ),
);
$accepted_btc_in_sats     = 'core has no fractional BTC: a BTC price is invoiced as the same amount in SATS';
$accepted_missing         = array( 'btcpay' => array( 'body.orderId' => 'BTCPay Greenfield has no top-level orderId; metadata.orderId carries it' ) );
$accepted_missing_headers = array( 'btcpay' => array( 'accept' => 'core sends no Accept header to BTCPay Server' ) );
$accepted_extra_requests  = array(
	array(
		'provider' => 'coinsnap',
		'method'   => 'GET',
		'path'     => '#^/api/stores/[^/]+/invoices/[A-Za-z0-9_-]+$#',
		'answers'  => array( 'unknown', 'error-500', 'network-error' ),
		'reason'   => 'core asks Coinsnap\'s legacy invoice path after the v1 path failed or did not know the invoice',
	),
);

/* =================================================================================================
 * BEGIN CANNED PROVIDER (fake Coinsnap / BTCPay Server answers; the recording was made with exactly
 * these functions, copied verbatim into the capture tool, so the browser JSON and the state compare).
 * ============================================================================================== */

/** A reply as wp_remote_request() returns it. */
function parity_reply( int $code, $body ): array {
	$headers = class_exists( '\WpOrg\Requests\Utility\CaseInsensitiveDictionary' )
		? new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) )
		: array( 'content-type' => 'application/json' );
	return array( 'headers' => $headers, 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}

/** The smallest amount of a currency, as a float: what a "wrong amount" invoice was paid with. */
function parity_smallest( string $currency ): float {
	$c = strtoupper( $currency );
	if ( 'BTC' === $c ) {
		return 0.00000001;
	}
	return in_array( $c, array( 'SATS', 'JPY' ), true ) ? 1.0 : 0.01;
}

/**
 * The invoice the provider returns when it creates one. Coinsnap: amount in sats (fixed test rate:
 * 1 fiat unit = 1000 sats), invoiceAmount and fiatAmount in the invoice currency (numbers), metadata
 * with the top-level orderId copied in. BTCPay: amount in the invoice currency (a string), metadata
 * as sent.
 */
function parity_fake_invoice( bool $btcpay, array $sent, string $id ): array {
	$currency = (string) ( $sent['currency'] ?? '' );
	$asked    = (float) ( $sent['amount'] ?? 0 );
	$meta     = is_array( $sent['metadata'] ?? null ) ? $sent['metadata'] : array();
	if ( $btcpay ) {
		return array( 'id' => $id, 'status' => 'New', 'additionalStatus' => 'None', 'amount' => (string) ( $sent['amount'] ?? '' ), 'currency' => $currency, 'metadata' => $meta, 'checkoutLink' => 'https://pay.parity.test/i/' . $id );
	}
	$sats = 'SATS' === $currency ? $asked : ( 'BTC' === $currency ? $asked * 100000000 : $asked * 1000 );
	if ( isset( $sent['orderId'] ) ) {
		$meta['orderId'] = $sent['orderId'];
	}
	return array( 'id' => $id, 'status' => 'New', 'additionalStatus' => 'None', 'amount' => (int) round( $sats ), 'invoiceAmount' => $asked, 'fiatAmount' => $asked, 'currency' => $currency, 'orderId' => (string) ( $sent['orderId'] ?? '' ), 'metadata' => $meta, 'checkoutLink' => 'https://pay.parity.test/i/' . $id );
}

/**
 * The provider's answer to GET .../invoices/{id} for a named canned answer.
 * @return array{0:int,1:mixed}|WP_Error [HTTP status, body], or a network error
 */
function parity_fake_answer( bool $btcpay, string $answer, ?array $inv ) {
	if ( null === $inv || 'unknown' === $answer ) {
		return $btcpay ? array( 404, array( 'code' => 'invoice-not-found', 'message' => 'The invoice was not found' ) ) : array( 400, array( 'message' => 'Invoice not found' ) );
	}
	if ( 'network-error' === $answer ) {
		return new WP_Error( 'http_request_failed', 'cURL error 7: parity test network error' );
	}
	if ( 'error-500' === $answer ) {
		return array( 500, array( 'message' => 'parity test: server error' ) );
	}
	$settled = array( 'settled', 'settled-wrong-amount', 'settled-wrong-currency', 'settled-other-post', 'settled-other-paywall', 'settled-marked' );
	if ( in_array( $answer, $settled, true ) ) {
		$inv['status'] = 'Settled';
	} elseif ( 'new' === $answer ) {
		$inv['status'] = 'New';
	} elseif ( 'expired' === $answer ) {
		$inv['status'] = 'Expired';
	} else {
		return array( 500, array( 'message' => 'parity test: unknown canned answer ' . $answer ) );
	}
	if ( 'settled-wrong-amount' === $answer ) {
		$small = parity_smallest( (string) $inv['currency'] );
		if ( $btcpay ) {
			$inv['amount'] = rtrim( rtrim( sprintf( '%.8F', $small ), '0' ), '.' );
		} else {
			$inv['amount']        = 'SATS' === $inv['currency'] ? (int) $small : max( 1, (int) round( 'BTC' === $inv['currency'] ? $small * 100000000 : $small * 1000 ) );
			$inv['invoiceAmount'] = $small;
			$inv['fiatAmount']    = $small;
		}
	}
	if ( 'settled-wrong-currency' === $answer ) {
		$inv['currency'] = 'USD' === $inv['currency'] ? 'EUR' : 'USD';
	}
	if ( 'settled-other-post' === $answer ) {
		$inv['metadata']['postId'] = (string) ( (int) ( $inv['metadata']['postId'] ?? 0 ) + 100000 );
	}
	if ( 'settled-other-paywall' === $answer ) {
		$inv['metadata']['paywallId'] = (string) ( (int) ( $inv['metadata']['paywallId'] ?? 0 ) + 100000 );
	}
	if ( 'settled-marked' === $answer ) {
		$inv['additionalStatus'] = 'Marked';
	}
	return array( 200, $inv );
}

/**
 * Answer one request to the fake provider. $store is a folder where created invoices are kept between
 * the site's requests. Answers 'create-refused' with a 400 to the create call.
 * @return array|WP_Error a wp_remote_request() reply
 */
function parity_fake_provider( bool $btcpay, string $method, string $path, string $body_raw, string $answer, string $store ) {
	if ( 'POST' === $method && preg_match( '#^/api/v1/stores/[^/]+/invoices$#', $path ) ) {
		if ( 'create-refused' === $answer ) {
			return $btcpay
				? parity_reply( 400, array( array( 'path' => 'amount', 'message' => 'Amount is below the minimum' ) ) )
				: parity_reply( 400, array( 'message' => 'Amount must be a number greater than 0.', 'field' => 'amount' ) );
		}
		$sent = json_decode( $body_raw, true );
		$id   = 'parity' . wp_generate_password( 12, false, false );
		$inv  = parity_fake_invoice( $btcpay, is_array( $sent ) ? $sent : array(), $id );
		file_put_contents( $store . '/inv-' . $id . '.json', wp_json_encode( $inv ) );
		return parity_reply( 200, $inv );
	}
	if ( 'GET' === $method && preg_match( '#^/api/v1/stores/[^/]+/invoices/([A-Za-z0-9_-]+)$#', $path, $m ) ) {
		$file = $store . '/inv-' . $m[1] . '.json';
		$inv  = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
		$a    = parity_fake_answer( $btcpay, $answer, is_array( $inv ) ? $inv : null );
		return is_wp_error( $a ) ? $a : parity_reply( $a[0], $a[1] );
	}
	return parity_reply( 404, array( 'message' => 'parity test: not faked' ) );
}

/* ============================================================================ END CANNED PROVIDER */

/** A recorded step of a BTC paywall, as it is after the move: currency SATS, amount in sats (body top level and row). */
function parity_btc_in_sats( array $step ): array {
	$sats = function ( $v ) {
		return (string) (int) round( (float) $v * 100000000 );
	};
	foreach ( (array) ( $step['requests'] ?? array() ) as $i => $req ) {
		if ( is_array( $req['body'] ?? null ) && 'BTC' === ( $req['body']['currency'] ?? '' ) ) {
			$step['requests'][ $i ]['body']['currency'] = 'SATS';
			$step['requests'][ $i ]['body']['amount']   = $sats( $req['body']['amount'] );
		}
	}
	if ( is_array( $step['row'] ?? null ) && 'BTC' === ( $step['row']['currency'] ?? '' ) ) {
		$step['row']['currency'] = 'SATS';
		$step['row']['amount']   = $sats( $step['row']['amount'] );
	}
	return $step;
}

/* -------------------------------------------------------------------------------------------------
 * Site side: this file loaded by the run's mu-plugin loader inside the site's own request.
 * ---------------------------------------------------------------------------------------------- */

function parity_server(): void {
	$h = function ( string $name ): string {
		$k = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		return isset( $_SERVER[ $k ] ) ? (string) wp_unslash( $_SERVER[ $k ] ) : ''; // phpcs:ignore
	};
	$GLOBALS['parity_srv'] = array(
		'file'     => PARITY_SERVER_DIR . '/cap-' . (int) $h( 'X-Parity-Step' ) . '.json',
		'answer'   => preg_replace( '/[^a-z0-9-]/', '', $h( 'X-Parity-Answer' ) ),
		'requests' => array(),
	);
	$provider = 'btcpay' === $h( 'X-Parity-Provider' ) ? 'btcpay' : 'coinsnap';
	parity_configure( $provider );
	if ( '1' === $h( 'X-Parity-Https' ) ) {
		$_SERVER['HTTPS'] = 'on'; // as on a site served over https
	}
	parity_server_save();
	add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$body   = $args['body'] ?? '';
		$body   = is_string( $body ) ? $body : (string) wp_json_encode( $body );
		$host   = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$kind   = null;
		foreach ( PARITY_CREDENTIALS as $name => $c ) {
			$kind = $c['host'] === $host ? $name : $kind;
		}
		$GLOBALS['parity_srv']['requests'][] = array(
			'provider'     => $kind,
			'method'       => $method,
			'url'          => (string) $url,
			'header_names' => array_keys( (array) ( $args['headers'] ?? array() ) ),
			'body'         => $body,
		);
		parity_server_save();
		if ( null === $kind ) {
			return new WP_Error( 'http_request_failed', 'parity test: offline' );
		}
		return parity_fake_provider( 'btcpay' === $kind, $method, (string) wp_parse_url( (string) $url, PHP_URL_PATH ), $body, $GLOBALS['parity_srv']['answer'], PARITY_SERVER_DIR );
	}, PHP_INT_MAX, 3 );
}

function parity_server_save(): void {
	file_put_contents( $GLOBALS['parity_srv']['file'], wp_json_encode( $GLOBALS['parity_srv']['requests'] ) );
}

/* -------------------------------------------------------------------------------------------------
 * Comparison helpers (wp-cli side)
 * ---------------------------------------------------------------------------------------------- */

/** Lifetime of the run's mu-plugin loader in seconds (a full run takes a few minutes). */
const PARITY_LOADER_TTL = 3600;

const PARITY_PATTERNS = array(
	'orderId'   => 'paywall-[0-9]+-[0-9]+-[0-9a-f]{12}',
	'invoiceId' => 'parity[A-Za-z0-9]{12}',
	'paywallId' => '[0-9]+',
	'postId'    => '[0-9]+',
	'version'   => '[0-9][0-9A-Za-z.+-]*',
	'host'      => '[A-Za-z0-9.:-]+',
	'storeId'   => '[A-Za-z0-9_-]+',
	'permalink' => 'https?://[^\s"]+',
	'token'     => '[a-f0-9]{64}',
);

function p_ok( string $name, bool $cond, array $details = array() ): void {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	if ( ! $cond ) {
		foreach ( $details as $d ) {
			echo "     $d\n";
		}
	}
	$GLOBALS[ $cond ? 'p_pass' : 'p_fail' ]++;
}

function p_json( $v ): string {
	return (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}

function parity_describe( array $r ): string {
	return $r['method'] . ' ' . preg_replace( '#/stores/[^/]+#', '/stores/{id}', (string) wp_parse_url( $r['url'], PHP_URL_PATH ) );
}

/**
 * Does an actual string match a recorded string that may hold placeholders? Binds each placeholder to
 * the actual value it stands for; a placeholder already bound to another value in this case is a conflict.
 */
function p_match( string $recorded, string $actual, string $where, array &$bind, array &$conflicts ): bool {
	$names = implode( '|', array_keys( PARITY_PATTERNS ) );
	if ( ! preg_match_all( '/<(' . $names . ')>/', $recorded, $tokens ) ) {
		return $recorded === $actual;
	}
	$parts = preg_split( '/<(?:' . $names . ')>/', $recorded );
	$re    = '';
	foreach ( $parts as $i => $literal ) {
		$re .= preg_quote( $literal, '#' );
		if ( isset( $tokens[1][ $i ] ) ) {
			$re .= '(' . PARITY_PATTERNS[ $tokens[1][ $i ] ] . ')';
		}
	}
	if ( ! preg_match( '#^' . $re . '$#', $actual, $m ) ) {
		return false;
	}
	foreach ( $tokens[1] as $i => $name ) {
		if ( isset( $bind[ $name ] ) && $bind[ $name ]['value'] !== $m[ $i + 1 ] ) {
			$conflicts[] = "<$name> holds two different values: " . p_json( $bind[ $name ]['value'] ) . " at {$bind[ $name ]['where']} and " . p_json( $m[ $i + 1 ] ) . " at $where";
		} elseif ( ! isset( $bind[ $name ] ) ) {
			$bind[ $name ] = array( 'value' => $m[ $i + 1 ], 'where' => $where );
		}
	}
	return true;
}

function p_type( $v ): string {
	if ( is_int( $v ) || is_float( $v ) ) {
		return 'number';
	}
	if ( is_array( $v ) ) {
		return ( array() === $v || array_keys( $v ) === range( 0, count( $v ) - 1 ) ) ? 'list' : 'object';
	}
	return gettype( $v ); // string, boolean, NULL
}

/** Differences between a recorded and an actual JSON value, one line each. */
function p_diff( $before, $after, string $path, string $allow_prefix, array &$bind, array &$conflicts, array &$out ): void {
	$tb  = p_type( $before );
	$ta  = p_type( $after );
	$rel = $allow_prefix . preg_replace( '/^(?:steps\.\d+\.requests\.\d+\.body|steps\.\d+\.response\.body)\.?/', '', $path );
	$num_rule = $GLOBALS['accepted_numeric'][ $GLOBALS['parity_provider'] ][ $rel ] ?? null;
	if ( null !== $num_rule && ( is_string( $before ) || is_int( $before ) || is_float( $before ) ) && ( is_string( $after ) || is_int( $after ) || is_float( $after ) )
		&& is_numeric( $before ) && is_numeric( $after ) ) {
		if ( (float) $before === (float) $after ) {
			if ( p_json( $before ) !== p_json( $after ) ) {
				echo "INFO accepted: $path " . p_json( $before ) . ' now ' . p_json( $after ) . " ($rel): $num_rule\n";
			}
		} else {
			$out[] = "$path: value changed from " . p_json( $before ) . ' to ' . p_json( $after );
		}
		return;
	}
	if ( 'list' === $tb && array() === $before && 'object' === $ta ) {
		$tb = 'object'; // An empty JSON object decodes like an empty list.
	}
	if ( $tb !== $ta ) {
		$out[] = "$path: type changed from $tb to $ta (before " . p_json( $before ) . ', now ' . p_json( $after ) . ')';
		return;
	}
	if ( 'object' === $tb ) {
		foreach ( $before as $k => $v ) {
			if ( ! array_key_exists( $k, $after ) ) {
				$rel = $allow_prefix . preg_replace( '/^(?:steps\.\d+\.requests\.\d+\.body|steps\.\d+\.response\.body)\.?/', '', "$path.$k" );
				$why = $GLOBALS['accepted_missing'][ $GLOBALS['parity_provider'] ][ $rel ] ?? null;
				if ( null !== $why ) {
					echo "INFO accepted: $path.$k not sent any more ($rel): $why\n";
				} else {
					$out[] = "$path.$k: missing (before " . p_json( $v ) . ')';
				}
			} else {
				p_diff( $v, $after[ $k ], "$path.$k", $allow_prefix, $bind, $conflicts, $out );
			}
		}
		foreach ( $after as $k => $v ) {
			if ( array_key_exists( $k, $before ) ) {
				continue;
			}
			$allow = $allow_prefix . preg_replace( '/^(?:steps\.\d+\.requests\.\d+\.body|steps\.\d+\.response\.body)\.?/', '', "$path.$k" );
			$rule = $GLOBALS['allowed_new_keys'][ $allow ] ?? null;
			if ( is_array( $rule ) && ( $rule[2] !== $GLOBALS['parity_provider'] || $rule[1] !== $v ) ) {
				$out[] = "$path.$k: new key allowed only as " . p_json( $rule[1] ) . " for {$rule[2]}, now " . p_json( $v ) . " ({$GLOBALS['parity_provider']})";
			} elseif ( null !== $rule ) {
				echo "INFO new key $path.$k allowed ($allow): " . ( is_array( $rule ) ? $rule[0] : $rule ) . "\n";
			} else {
				$out[] = "$path.$k: new key, not in the allow-list as '$allow' (now " . p_json( $v ) . ')';
			}
		}
		return;
	}
	if ( 'list' === $tb ) {
		if ( count( $before ) !== count( $after ) ) {
			$out[] = "$path: " . count( $before ) . ' items before, ' . count( $after ) . ' now';
		}
		foreach ( $before as $i => $v ) {
			if ( array_key_exists( $i, $after ) ) {
				p_diff( $v, $after[ $i ], "$path.$i", $allow_prefix, $bind, $conflicts, $out );
			}
		}
		return;
	}
	if ( 'number' === $tb ) {
		$same = (float) $before === (float) $after;
	} elseif ( 'string' === $tb ) {
		$same = p_match( $before, $after, $path, $bind, $conflicts );
	} else {
		$same = $before === $after;
	}
	if ( ! $same ) {
		$out[] = "$path: value changed from " . p_json( $before ) . ' to ' . p_json( $after );
	}
}

/** A request body as recorded: null when empty, the decoded JSON, or the raw text. */
function p_body( string $raw ) {
	if ( '' === $raw ) {
		return null;
	}
	$d = json_decode( $raw, true );
	return ( null === $d && 'null' !== trim( $raw ) ) ? $raw : $d;
}

/** Set-Cookie header lines -> list of cookies with their attributes (value as sent). */
function p_cookies( $set_cookie ): array {
	$out = array();
	foreach ( (array) $set_cookie as $line ) {
		if ( '' === trim( (string) $line ) ) {
			continue; // no Set-Cookie header: wp_remote_retrieve_header() returns ''
		}
		$parts = array_map( 'trim', explode( ';', (string) $line ) );
		$nv    = explode( '=', (string) array_shift( $parts ), 2 );
		$c     = array( 'name' => $nv[0], 'value' => urldecode( $nv[1] ?? '' ), 'path' => null, 'domain' => null, 'secure' => false, 'httponly' => false, 'samesite' => null, 'max_age' => null );
		foreach ( $parts as $p ) {
			$av = explode( '=', $p, 2 );
			$a  = strtolower( $av[0] );
			if ( 'path' === $a || 'domain' === $a || 'samesite' === $a ) {
				$c[ $a ] = $av[1] ?? '';
			} elseif ( 'max-age' === $a ) {
				$c['max_age'] = (int) ( $av[1] ?? 0 );
			} elseif ( 'secure' === $a || 'httponly' === $a ) {
				$c[ $a ] = true;
			}
		}
		$out[] = $c;
	}
	return $out;
}

/** One HTTP request to the site, as the visitor, with the run's capture switched on for it. */
function parity_http( string $method, string $url, array $body, array $opts ) {
	$seq = ++$GLOBALS['parity_seq'];
	$res = wp_remote_request( $url, array(
		'method'      => $method,
		'timeout'     => 60,
		'redirection' => 0,
		'body'        => $body ? $body : null,
		'cookies'     => $GLOBALS['parity_visitor'],
		'headers'     => array(
			'X-Parity-Key'      => $GLOBALS['parity_key'],
			'X-Parity-Step'     => (string) $seq,
			'X-Parity-Provider' => (string) $GLOBALS['parity_provider'],
			'X-Parity-Answer'   => (string) $opts['answer'],
			// The https switch only for the AJAX actions: a page view over "https" would be redirected to the http site URL.
			'X-Parity-Https'    => ! empty( $GLOBALS['parity_https'] ) && 'POST' === $method ? '1' : '0',
		),
	) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$file    = $GLOBALS['parity_dir'] . '/cap-' . $seq . '.json';
	$capture = null;
	if ( is_file( $file ) ) {
		$all     = json_decode( (string) file_get_contents( $file ), true );
		$all     = is_array( $all ) ? $all : array();
		$capture = array( 'provider' => array(), 'other' => array() );
		foreach ( $all as $r ) {
			$capture[ null === $r['provider'] ? 'other' : 'provider' ][] = $r;
		}
	}
	return array( 'response' => $res, 'capture' => $capture );
}

/* -------------------------------------------------------------------------------------------------
 * Site side or wp-cli side?
 * ---------------------------------------------------------------------------------------------- */

if ( defined( 'PARITY_SERVER_KEY' ) ) {
	parity_server();
	return;
}

/* -------------------------------------------------------------------------------------------------
 * wp-cli side: the test
 * ---------------------------------------------------------------------------------------------- */

// Only on a site marked as a throwaway test site, and only under wp-cli (see the header).
$parity_opt_in = '1' === (string) getenv( 'COINSNAP_PAYWALL_TEST_SITE' )
	|| ( defined( 'COINSNAP_PAYWALL_TEST_SITE' ) && true === COINSNAP_PAYWALL_TEST_SITE );
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! $parity_opt_in ) {
	echo "FAIL refused: this test writes into wp-content/mu-plugins and creates posts. Run it only on a throwaway test site,\n"
		. "     under wp-cli, with COINSNAP_PAYWALL_TEST_SITE=1 in the environment or define( 'COINSNAP_PAYWALL_TEST_SITE', true ) in wp-config.php.\n"
		. "\n0 passed, 1 failed\n";
	exit( 1 );
}

$GLOBALS['allowed_new_keys']         = $allowed_new_keys;
$GLOBALS['accepted_numeric']         = $accepted_numeric;
$GLOBALS['accepted_missing']         = $accepted_missing;
$GLOBALS['accepted_missing_headers'] = $accepted_missing_headers;
$GLOBALS['accepted_extra_requests']  = $accepted_extra_requests;
$GLOBALS['p_fail']               = 0;
$GLOBALS['p_pass']               = 0;
$GLOBALS['parity_seq']           = 0;
$GLOBALS['parity_visitor']       = array();
$GLOBALS['parity_provider']      = 'coinsnap';
$GLOBALS['parity_https']         = false;
$GLOBALS['parity_page_problems'] = array();
$GLOBALS['parity_posts']         = array();

$fixture_file = getenv( 'PARITY_FIXTURE' ) ? (string) getenv( 'PARITY_FIXTURE' ) : __DIR__ . '/fixtures/invoice-body-before.json';
$fixture      = json_decode( (string) file_get_contents( $fixture_file ), true );
if ( ! is_array( $fixture ) || empty( $fixture['cases'] ) || ! is_array( $fixture['cases'] ) ) {
	echo "FAIL fixture not readable or without cases: $fixture_file\n\n0 passed, 1 failed\n";
	exit( 1 );
}
echo 'Fixture: ' . $fixture_file . ' (' . count( $fixture['cases'] ) . " cases)\n";

// Nothing this process sends leaves the site: only requests to the site itself go out.
$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $site_host ) {
	return wp_parse_url( (string) $url, PHP_URL_HOST ) === $site_host ? $pre : new WP_Error( 'http_request_failed', 'parity test: offline' );
}, PHP_INT_MAX, 3 );

// The run's loader and capture folder.
$GLOBALS['parity_key'] = bin2hex( random_bytes( 16 ) );
$upload                = wp_upload_dir( null, false );
$GLOBALS['parity_dir'] = rtrim( (string) $upload['basedir'], '/' ) . '/parity-test-' . $GLOBALS['parity_key'];
$loader                = rtrim( WPMU_PLUGIN_DIR, '/' ) . '/parity-test-loader-' . $GLOBALS['parity_key'] . '.php';
$self                  = realpath( __FILE__ );
// What this run created, and only that, is removed when the process ends, however it ends. The cleanup is
// registered before anything is written, and it never touches a file it did not create.
$GLOBALS['parity_created'] = array( 'loader' => false, 'dir' => false );
function parity_cleanup(): void {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done   = true;
	$loader = $GLOBALS['parity_loader'] ?? '';
	if ( $GLOBALS['parity_created']['loader'] && '' !== $loader && is_file( $loader ) ) {
		unlink( $loader );
	}
	if ( $GLOBALS['parity_created']['dir'] && is_dir( $GLOBALS['parity_dir'] ) ) {
		foreach ( (array) glob( $GLOBALS['parity_dir'] . '/*' ) as $f ) {
			unlink( $f );
		}
		rmdir( $GLOBALS['parity_dir'] );
	}
	foreach ( $GLOBALS['parity_posts'] as $p ) {
		wp_delete_post( $p, true );
	}
}
$GLOBALS['parity_loader'] = $loader;
register_shutdown_function( 'parity_cleanup' );
if ( function_exists( 'pcntl_async_signals' ) && function_exists( 'pcntl_signal' ) && defined( 'SIGINT' ) && defined( 'SIGTERM' ) ) {
	pcntl_async_signals( true );
	foreach ( array( SIGINT, SIGTERM ) as $parity_signal ) {
		pcntl_signal( $parity_signal, function () {
			echo "\nINTERRUPTED: cleaning up\n";
			exit( 130 ); // exit() runs parity_cleanup() through the shutdown function.
		} );
	}
}
$ok = false;
if ( $self && ! file_exists( $GLOBALS['parity_dir'] ) && wp_mkdir_p( $GLOBALS['parity_dir'] ) ) {
	$GLOBALS['parity_created']['dir'] = true;
	$fh = wp_mkdir_p( WPMU_PLUGIN_DIR ) ? @fopen( $loader, 'x' ) : false; // 'x': fails if the file exists, never overwrites.
	if ( false !== $fh ) {
		$GLOBALS['parity_created']['loader'] = true;
		// The loader removes itself (and its capture folder) on the first site request after PARITY_LOADER_TTL,
		// so even a run killed without a chance to clean up (SIGKILL, or a signal without the pcntl extension)
		// leaves nothing behind for long; until then it does nothing for a request without the run's key.
		$ttl     = (int) getenv( 'PARITY_LOADER_TTL_SECONDS' ); // shorter only, for the test of this cleanup itself
		$expires = time() + ( $ttl >= 5 && $ttl < PARITY_LOADER_TTL ? $ttl : PARITY_LOADER_TTL );
		$ok = false !== fwrite( $fh, "<?php\n// Written by coinsnap-paywall tests/parity-test.php for one run and deleted at its end. Active only for that run's requests.\n"
			. "if ( time() > $expires ) {\n"
			. "\tforeach ( (array) glob( " . var_export( $GLOBALS['parity_dir'], true ) . " . '/*' ) as \$f ) { @unlink( \$f ); }\n"
			. "\t@rmdir( " . var_export( $GLOBALS['parity_dir'], true ) . " );\n\t@unlink( __FILE__ );\n\treturn;\n}\n"
			. "if ( isset( \$_SERVER['HTTP_X_PARITY_KEY'] ) && hash_equals( " . var_export( $GLOBALS['parity_key'], true ) . ", (string) \$_SERVER['HTTP_X_PARITY_KEY'] ) ) {\n"
			. "\tdefine( 'PARITY_SERVER_KEY', true );\n\tdefine( 'PARITY_SERVER_DIR', " . var_export( $GLOBALS['parity_dir'], true ) . " );\n"
			. "\trequire " . var_export( $self, true ) . ";\n}\n" );
		fclose( $fh );
	}
}
p_ok( 'setup: capture loader written as a new file (wp-content/mu-plugins and uploads writable, no file of that name before)', (bool) $ok, array( "loader $loader", 'folder ' . $GLOBALS['parity_dir'] ) );
$probe = parity_http( 'GET', home_url( '/' ), array(), array( 'answer' => '' ) );
p_ok( 'setup: the site answers and its request is captured', is_array( $probe ) && is_array( $probe['capture'] ), array( is_wp_error( $probe ) ? $probe->get_error_message() : 'no capture file: the loader did not run in the site request' ) );
if ( $GLOBALS['p_fail'] ) {
	echo "\n" . $GLOBALS['p_pass'] . ' passed, ' . $GLOBALS['p_fail'] . " failed\n";
	exit( 1 );
}

$plugin_data    = get_file_data( dirname( __DIR__ ) . '/coinsnap-paywall.php', array( 'Version' => 'Version' ) );
$plugin_version = (string) $plugin_data['Version'];
$ajax_url       = admin_url( 'admin-ajax.php' );
$compared       = 0;
global $wpdb;
$table = $wpdb->prefix . 'coinsnap_paywall_invoices';

foreach ( $fixture['cases'] as $case ) {
	$id = (string) ( $case['id'] ?? '?' );
	if ( empty( $case['steps'] ) || ! is_array( $case['steps'] ) ) {
		p_ok( "$id: case has recorded steps", false );
		continue;
	}
	$GLOBALS['parity_provider'] = (string) $case['provider'];
	$GLOBALS['parity_https']    = ! empty( $case['https'] );
	$GLOBALS['parity_visitor']  = array(); // a new visitor per case
	$cred                       = PARITY_CREDENTIALS[ $GLOBALS['parity_provider'] ];

	// The paywall and the post, through the post type and its meta.
	$paywall_id = 0;
	if ( ! empty( $case['paywall'] ) ) {
		$paywall_id = wp_insert_post( array( 'post_type' => 'paywall-shortcode', 'post_status' => 'publish', 'post_title' => (string) $case['paywall']['title'] ) );
		$GLOBALS['parity_posts'][] = $paywall_id;
		foreach ( (array) $case['paywall']['meta'] as $k => $v ) {
			update_post_meta( $paywall_id, $k, $v );
		}
	}
	$post_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => (string) $case['post']['title'], 'post_content' => str_replace( '<paywallId>', (string) $paywall_id, (string) $case['post']['content'] ) ) );
	$GLOBALS['parity_posts'][] = $post_id;

	$bind      = array();
	$conflicts = array();
	$issued    = array();
	$expires   = null; // access_expires before the step
	$seen      = array_flip( (array) glob( $GLOBALS['parity_dir'] . '/inv-*.json' ) ); // invoices of earlier cases

	$btc_case = 'BTC' === ( $case['paywall']['meta']['_coinsnap_paywall_currency'] ?? '' );
	if ( $btc_case ) {
		echo "INFO accepted: $id: invoice currency BTC read as SATS, amount x 100000000 (request body and row): $accepted_btc_in_sats\n";
	}
	foreach ( $case['steps'] as $si => $step ) {
		if ( $btc_case ) {
			$step = parity_btc_in_sats( $step );
		}
		$label = "$id: step $si (" . $step['action'] . ( '' !== (string) ( $step['answer'] ?? '' ) ? ', provider answers ' . $step['answer'] : '' ) . ')';
		if ( ! empty( $step['pause_seconds'] ) ) {
			sleep( (int) $step['pause_seconds'] );
		}
		$r = parity_http( 'POST', $ajax_url, array( 'action' => $step['action'], 'postId' => (string) $post_id ), array( 'answer' => (string) ( $step['answer'] ?? '' ) ) );
		if ( is_wp_error( $r ) || null === $r['capture'] ) {
			p_ok( "$label: the site answered and its request was captured", false, array( is_wp_error( $r ) ? $r->get_error_message() : 'no capture file' ) );
			continue;
		}
		$res = $r['response'];
		foreach ( $r['capture']['other'] as $o ) {
			echo "INFO $label: request to another host (blocked): " . $o['method'] . ' ' . wp_parse_url( $o['url'], PHP_URL_HOST ) . "\n";
		}
		$sent = array();
		foreach ( $r['capture']['provider'] as $req ) {
			$extra = null;
			foreach ( $GLOBALS['accepted_extra_requests'] as $x ) {
				if ( $x['provider'] === $GLOBALS['parity_provider'] && $x['method'] === $req['method'] && in_array( (string) ( $step['answer'] ?? '' ), $x['answers'], true )
					&& preg_match( $x['path'], (string) wp_parse_url( $req['url'], PHP_URL_PATH ) ) ) {
					$extra = $x;
				}
			}
			if ( null !== $extra ) {
				echo "INFO accepted: $label: extra request " . parity_describe( $req ) . ': ' . $extra['reason'] . "\n";
				continue;
			}
			$sent[] = $req;
		}
		foreach ( (array) glob( $GLOBALS['parity_dir'] . '/inv-*.json' ) as $f ) {
			if ( ! isset( $seen[ $f ] ) ) {
				$issued[ substr( basename( $f, '.json' ), 4 ) ] = true; // issued by the fake provider in this case
			}
		}

		// 1. Provider requests, in order.
		$problems = array();
		$recorded = (array) ( $step['requests'] ?? array() );
		if ( count( $recorded ) !== count( $sent ) ) {
			$problems[] = count( $recorded ) . ' provider request(s) recorded, ' . count( $sent ) . ' sent now' . ( $sent ? ': ' . implode( ', ', array_map( 'parity_describe', $sent ) ) : '' );
		}
		foreach ( $recorded as $i => $rec ) {
			$rl = "request $i (" . $rec['method'] . ' ' . preg_replace( '#^https?://<host>#', '', $rec['url'] ) . ')';
			if ( ! isset( $sent[ $i ] ) ) {
				$problems[] = "$rl: not sent";
				continue;
			}
			$s = $sent[ $i ];
			$compared++;
			if ( $rec['method'] !== $s['method'] ) {
				$problems[] = "$rl: method now " . $s['method'];
			}
			$u       = wp_parse_url( $s['url'] );
			$url_now = ( $u['scheme'] ?? '' ) . '://' . ( $u['host'] ?? '' ) . ( isset( $u['port'] ) ? ':' . $u['port'] : '' ) . ( $u['path'] ?? '' ) . ( isset( $u['query'] ) ? '?' . $u['query'] : '' );
			if ( ! p_match( $rec['url'], $url_now, "steps.$si.requests.$i.url", $bind, $conflicts ) ) {
				$problems[] = "$rl: URL path now " . preg_replace( '#/stores/[^/]+#', '/stores/{id}', (string) ( $u['path'] ?? '' ) );
			}
			$now_names = array_map( 'strtolower', $s['header_names'] );
			foreach ( $rec['header_names'] as $hn ) {
				if ( ! in_array( strtolower( $hn ), $now_names, true ) ) {
					$why = $GLOBALS['accepted_missing_headers'][ $GLOBALS['parity_provider'] ][ strtolower( $hn ) ] ?? null;
					if ( null !== $why ) {
						echo "INFO accepted: $label: $rl: header $hn not sent: $why\n";
					} else {
						$problems[] = "$rl: header $hn not sent";
					}
				}
			}
			$extra = array_diff( $now_names, array_map( 'strtolower', $rec['header_names'] ) );
			if ( $extra ) {
				echo "INFO $label: $rl: extra header names: " . implode( ', ', $extra ) . "\n";
			}
			p_diff( $rec['body'], p_body( (string) $s['body'] ), "steps.$si.requests.$i.body", 'body.', $bind, $conflicts, $problems );
		}
		p_ok( "$label: provider requests have the recorded number, method, URL path, header names and body (every key, value and type)", array() === $problems, $problems );

		// 2. JSON returned to the browser.
		$problems = array();
		$code     = (int) wp_remote_retrieve_response_code( $res );
		$json     = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( empty( $step['response']['body'] ) ) {
			$problems[] = 'no browser JSON recorded for this step';
		}
		if ( ! is_array( $json ) || array() === $json ) {
			$problems[] = 'the action returned no JSON: ' . substr( (string) wp_remote_retrieve_body( $res ), 0, 200 );
		}
		if ( $code !== (int) ( $step['response']['status'] ?? 0 ) ) {
			$problems[] = 'HTTP status ' . ( $step['response']['status'] ?? '?' ) . " recorded, $code now";
		}
		if ( is_array( $json ) && ! empty( $step['response']['body'] ) ) {
			p_diff( $step['response']['body'], $json, "steps.$si.response.body", 'response.', $bind, $conflicts, $problems );
		}
		p_ok( "$label: JSON returned to the browser has the recorded status, every recorded key with the same value and type, and no unlisted new key", array() === $problems, $problems );

		// 3. Cookies set on the response (names and attributes; values only through <token>).
		$problems = array();
		$now_c    = p_cookies( wp_remote_retrieve_header( $res, 'set-cookie' ) );
		$by_name  = array();
		foreach ( $now_c as $c ) {
			$by_name[ $c['name'] ] = $c;
			if ( '' !== $c['value'] && 'deleted' !== $c['value'] && ( null === $c['max_age'] || $c['max_age'] > 0 ) ) {
				$GLOBALS['parity_visitor'][ $c['name'] ] = $c['value'];
			} else {
				unset( $GLOBALS['parity_visitor'][ $c['name'] ] );
			}
		}
		$rec_names = array();
		foreach ( (array) ( $step['cookies'] ?? array() ) as $rc ) {
			$rec_names[] = $rc['name'];
			if ( ! isset( $by_name[ $rc['name'] ] ) ) {
				$problems[] = 'cookie ' . $rc['name'] . ': not set';
				continue;
			}
			$c = $by_name[ $rc['name'] ];
			if ( ! p_match( (string) $rc['value'], $c['value'], "steps.$si.cookies." . $rc['name'], $bind, $conflicts ) ) {
				$problems[] = 'cookie ' . $rc['name'] . ': value does not have the recorded form ' . $rc['value'];
			}
			foreach ( array( 'path', 'domain', 'secure', 'httponly', 'samesite' ) as $a ) {
				if ( ( $rc[ $a ] ?? null ) !== $c[ $a ] ) {
					$problems[] = 'cookie ' . $rc['name'] . ": $a " . p_json( $rc[ $a ] ?? null ) . ' recorded, ' . p_json( $c[ $a ] ) . ' now';
				}
			}
			if ( null === $c['max_age'] || null === ( $rc['max_age'] ?? null ) ? $c['max_age'] !== ( $rc['max_age'] ?? null ) : abs( $c['max_age'] - (int) $rc['max_age'] ) > 10 ) {
				$problems[] = 'cookie ' . $rc['name'] . ': lifetime (Max-Age) ' . p_json( $rc['max_age'] ?? null ) . ' recorded, ' . p_json( $c['max_age'] ) . ' now';
			}
		}
		foreach ( $by_name as $name => $c ) {
			if ( in_array( $name, $rec_names, true ) ) {
				continue;
			}
			if ( isset( $GLOBALS['allowed_new_keys'][ 'cookie.' . $name ] ) ) {
				echo "INFO $label: new cookie $name allowed: " . $GLOBALS['allowed_new_keys'][ 'cookie.' . $name ] . "\n";
			} else {
				$problems[] = "cookie $name: set now, not recorded and not in the allow-list as 'cookie.$name'";
			}
		}
		p_ok( "$label: cookies set on the response have the recorded names and attributes", array() === $problems, $problems );

		// 4. Resulting state: the row in the plugin's table and whether the visitor can read the post.
		$problems = array();
		// The invoice of this case: as seen through <invoiceId>, else the one invoice the fake issued in this case.
		$inv_id   = $bind['invoiceId']['value'] ?? ( 1 === count( $issued ) ? (string) array_key_first( $issued ) : '' );
		$row      = '' !== $inv_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE invoice_id = %s', $table, $inv_id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rec_row  = $step['row'] ?? null;
		$now      = time();
		if ( ! array_key_exists( 'row', $step ) || ! array_key_exists( 'access', $step ) ) {
			$problems[] = 'no state recorded for this step';
		} elseif ( null === $rec_row ) {
			if ( null !== $row ) {
				$problems[] = 'a row exists for the invoice, none was recorded';
			}
		} elseif ( null === $row ) {
			$problems[] = 'no row for the invoice ' . ( '' !== $inv_id ? $inv_id : '(no invoice ID seen)' ) . ', one was recorded';
		} else {
			foreach ( (array) $rec_row['columns'] as $col ) {
				if ( ! array_key_exists( $col, $row ) ) {
					$problems[] = "row: column $col missing";
				}
			}
			$new_cols = array_diff( array_keys( $row ), (array) $rec_row['columns'] );
			if ( $new_cols ) {
				echo "INFO $label: row has new columns: " . implode( ', ', $new_cols ) . "\n";
			}
			foreach ( array( 'status', 'duration_hours', 'amount', 'currency', 'provider' ) as $col ) {
				if ( (string) $rec_row[ $col ] !== (string) ( $row[ $col ] ?? '' ) ) {
					$problems[] = "row: $col " . p_json( $rec_row[ $col ] ) . ' recorded, ' . p_json( $row[ $col ] ?? null ) . ' now';
				}
			}
			$ae = $row['access_expires'] ?? null;
			if ( null === $rec_row['access_expires'] ) {
				if ( null !== $ae ) {
					$problems[] = "row: access_expires empty recorded, $ae now";
				}
			} elseif ( '<expires>' === $rec_row['access_expires'] ) {
				$want = $now + (int) $rec_row['duration_hours'] * HOUR_IN_SECONDS;
				if ( null === $ae || abs( strtotime( $ae . ' UTC' ) - $want ) > 300 ) {
					$problems[] = 'row: access_expires should be set to now + ' . $rec_row['duration_hours'] . ' hours by this step, is ' . p_json( $ae );
				} elseif ( $ae === $expires ) {
					$problems[] = "row: access_expires should be set by this step, but is unchanged ($ae)";
				}
			} elseif ( '<unchanged>' === $rec_row['access_expires'] ) {
				if ( null === $ae || $ae !== $expires ) {
					$problems[] = 'row: access_expires should stay ' . p_json( $expires ) . ', is ' . p_json( $ae ) . ' (access extended or reset)';
				}
			} else {
				$problems[] = 'row: unknown recorded access_expires ' . p_json( $rec_row['access_expires'] );
			}
			$expires = $ae;
		}
		$GLOBALS['parity_page_problems'] = array();
		$access                          = parity_has_access( $post_id );
		$problems                        = array_merge( $problems, $GLOBALS['parity_page_problems'] );
		if ( array_key_exists( 'access', $step ) && (bool) $step['access'] !== $access ) {
			$problems[] = 'access: ' . ( $step['access'] ? 'granted' : 'no access' ) . ' recorded, ' . ( $access ? 'granted' : 'no access' ) . ' now';
		}
		p_ok( "$label: resulting state (row and access to the post) as recorded", array() === $problems, $problems );
	}

	// One value per placeholder, and the value it must be.
	$expect = array(
		'paywallId' => (string) $paywall_id,
		'postId'    => (string) $post_id,
		'version'   => $plugin_version,
		'host'      => $cred['host'],
		'storeId'   => $cred['store_id'],
		// On an https request WordPress builds the permalink with https (home_url() follows is_ssl()).
		'permalink' => (string) ( empty( $case['https'] ) ? get_permalink( $post_id ) : set_url_scheme( (string) get_permalink( $post_id ), 'https' ) ),
	);
	foreach ( $expect as $name => $value ) {
		if ( isset( $bind[ $name ] ) && $bind[ $name ]['value'] !== $value ) {
			$conflicts[] = "<$name> at {$bind[ $name ]['where']} is not the " . ( 'storeId' === $name ? 'configured store' : 'expected value ' . p_json( $value ) );
		}
	}
	if ( isset( $bind['orderId'] ) && 0 !== strpos( $bind['orderId']['value'], "paywall-$paywall_id-$post_id-" ) ) {
		$conflicts[] = "<orderId> at {$bind['orderId']['where']} does not start with paywall-$paywall_id-$post_id-";
	}
	if ( isset( $bind['invoiceId'] ) && ! isset( $issued[ $bind['invoiceId']['value'] ] ) ) {
		$conflicts[] = "<invoiceId> at {$bind['invoiceId']['where']} is not an invoice the fake provider issued for this case";
	}
	p_ok( "$id: every placeholder stands for one value, the expected one", array() === $conflicts, $conflicts );
}

p_ok( 'run: at least one recorded provider request was compared', $compared > 0, array( "$compared compared" ) );
echo "\n" . $GLOBALS['p_pass'] . ' passed, ' . $GLOBALS['p_fail'] . " failed\n";
if ( $GLOBALS['p_fail'] ) {
	exit( 1 );
}
