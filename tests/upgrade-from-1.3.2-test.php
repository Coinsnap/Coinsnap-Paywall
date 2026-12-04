<?php
/**
 * Update from version 1.3.2, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-paywall/tests/upgrade-from-1.3.2-test.php
 *
 * 1.3.2 saved coinsnap_paywall_db_version = 2 for its own table (coinsnap_paywall_access, one row per
 * PHP session). This plugin keeps its invoices in coinsnap_paywall_invoices. The test puts the database
 * in the state 1.3.2 leaves behind and checks that the first request after the update creates the
 * invoice table, that a payment can be started and confirmed, and that rows of the old table unlock nothing.
 * The API is faked with pre_http_request; nothing leaves the site.
 * It drops and recreates this plugin's tables and overwrites its settings: never run it on a real site.
 */
if ( ! defined( 'ABSPATH' ) || PHP_SAPI !== 'cli' ) {
	exit;
}
if ( '1' !== (string) getenv( 'COINSNAP_PAYWALL_TEST_SITE' ) && ! ( defined( 'COINSNAP_PAYWALL_TEST_SITE' ) && true === COINSNAP_PAYWALL_TEST_SITE ) ) {
	echo "FAIL refused: throwaway test sites only (COINSNAP_PAYWALL_TEST_SITE=1)\n0 passed, 1 failed\n";
	exit( 1 );
}

$GLOBALS['t_fail']     = 0;
$GLOBALS['t_invoices'] = array();
function t_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['t_fail'] += $cond ? 0 : 1;
}
function t_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( $args['method'] ?? 'GET' );
	if ( 'POST' === $method && preg_match( '#/stores/[^/]+/invoices$#', $url ) ) {
		$body = json_decode( $args['body'], true );
		$id   = 'inv' . wp_generate_password( 12, false, false );
		$GLOBALS['t_invoices'][ $id ] = array( 'id' => $id, 'status' => 'New', 'amount' => 4167, 'fiatAmount' => (float) $body['amount'], 'currency' => $body['currency'], 'metadata' => $body['metadata'] ?? array(), 'checkoutLink' => 'https://pay.test/i/' . $id );
		return t_resp( 200, $GLOBALS['t_invoices'][ $id ] );
	}
	if ( 'GET' === $method && preg_match( '#/invoices/([A-Za-z0-9]+)$#', $url, $m ) && isset( $GLOBALS['t_invoices'][ $m[1] ] ) ) {
		return t_resp( 200, $GLOBALS['t_invoices'][ $m[1] ] );
	}
	return new WP_Error( 'http_request_failed', 'offline test' );
}, 10, 3 );

global $wpdb;
$sec    = 'Coinsnap_Paywall_Security';
$table  = $sec::table();
$access = $wpdb->prefix . 'coinsnap_paywall_access';

update_option( 'coinsnap_paywall_options', array( 'provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1' ) );
$paywall_id = wp_insert_post( array( 'post_type' => 'paywall-shortcode', 'post_status' => 'publish', 'post_title' => 'Wall' ) );
update_post_meta( $paywall_id, '_coinsnap_paywall_currency', 'EUR' );
update_post_meta( $paywall_id, '_coinsnap_paywall_price', '2.50' );
update_post_meta( $paywall_id, '_coinsnap_paywall_duration', '24' );
$post_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Article', 'post_content' => "Teaser [paywall_payment id=\"$paywall_id\"] Paid part" ) );
$options_before = get_option( 'coinsnap_paywall_options' );

// The database as 1.3.2 leaves it: its access table with a paid session, db version 2, no invoice table.
$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
$wpdb->query( "DROP TABLE IF EXISTS {$access}" );
$wpdb->query( "CREATE TABLE {$access} (id INT AUTO_INCREMENT PRIMARY KEY, post_id INT NOT NULL, session_id VARCHAR(128) NOT NULL, access_expires DATETIME NOT NULL, KEY post_session (post_id, session_id))" );
$wpdb->insert( $access, array( 'post_id' => $post_id, 'session_id' => 'oldsession1234567890', 'access_expires' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
update_option( 'coinsnap_paywall_db_version', '2' );
delete_option( $sec::UPGRADED_AT );

t_ok( 'this version does not reuse the database version number of 1.3.2', '2' !== $sec::DB_VERSION );

// First request after the update.
coinsnap_paywall_maybe_upgrade();

t_ok( 'invoice table exists after the update', $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
t_ok( 'database version is this version\'s', $sec::DB_VERSION === get_option( 'coinsnap_paywall_db_version' ) );
t_ok( 'the day for payments started before the update begins now', abs( (int) get_option( $sec::UPGRADED_AT ) - time() ) < 60 );
// The update renames 1.3.2's provider key to coinsnap-core's payment_provider; the values are the same.
$s_after = \CoinsnapCore\Admin\SettingsPage::get_settings_for( coinsnap_paywall_core() );
t_ok( 'settings are unchanged', $options_before['provider'] === $s_after['payment_provider'] && $options_before['coinsnap_api_key'] === $s_after['coinsnap_api_key'] && $options_before['coinsnap_store_id'] === $s_after['coinsnap_store_id'] && 3 === count( get_option( 'coinsnap_paywall_options' ) ) );
t_ok( 'the old access table is left alone', 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$access}" ) );

$_COOKIE = array( 'PHPSESSID' => 'oldsession1234567890' );
t_ok( 'a session row of 1.3.2 unlocks nothing', ! $sec::has_access( $post_id ) && false === $sec::refresh_access( $post_id )['paid'] );

$_COOKIE = array();
$link    = $sec::start_payment( $post_id );
$inv     = (string) array_key_last( $GLOBALS['t_invoices'] );
t_ok( 'a payment can be started', is_string( $link ) && '' !== $inv && 'pending' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE invoice_id = %s", $inv ) ) );
$GLOBALS['t_invoices'][ $inv ]['status'] = 'Settled';
t_ok( 'the paid invoice unlocks the post', true === $sec::refresh_access( $post_id )['paid'] && $sec::has_access( $post_id ) );

// A second run changes nothing (every later request).
$upgraded_at = get_option( $sec::UPGRADED_AT );
coinsnap_paywall_maybe_upgrade();
t_ok( 'running the update check again keeps the data', $sec::has_access( $post_id ) && $upgraded_at === get_option( $sec::UPGRADED_AT ) );
t_ok( 'no database error', '' === (string) $wpdb->last_error );

echo $GLOBALS['t_fail'] ? $GLOBALS['t_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['t_fail'] ) {
	exit( 1 );
}
