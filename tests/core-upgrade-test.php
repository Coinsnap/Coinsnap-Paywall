<?php
/**
 * The update from 1.3.3 to the version on coinsnap-core (database version 4), run inside a throwaway WordPress with
 * the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-paywall/tests/core-upgrade-test.php
 *
 * Puts the database in the state 1.3.3 leaves behind (its settings keys, the connection result, its invoice table
 * with a paid, a pending, an invalid, an expired and a pending BTC invoice, db version 3, no core table), runs the
 * request-time update, and checks: settings readable by core under its names, nothing re-entered; core's table holds
 * every invoice with the mapped status; core's amount record of each pending invoice accepts the right amount and
 * refuses a wrong one; the visitor who paid still has access; a second run changes nothing.
 * THROWAWAY TEST SITES ONLY: it drops and recreates this plugin's tables and overwrites its settings. It refuses to run
 * unless COINSNAP_PAYWALL_TEST_SITE=1 is in the environment or the constant is defined in wp-config.php.
 */
if ( ! defined( 'ABSPATH' ) || PHP_SAPI !== 'cli' ) {
	exit;
}
if ( '1' !== (string) getenv( 'COINSNAP_PAYWALL_TEST_SITE' ) && ! ( defined( 'COINSNAP_PAYWALL_TEST_SITE' ) && true === COINSNAP_PAYWALL_TEST_SITE ) ) {
	echo "FAIL refused: throwaway test sites only (COINSNAP_PAYWALL_TEST_SITE=1)\n0 passed, 1 failed\n";
	exit( 1 );
}

use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Webhook\InvoiceCheck;

$GLOBALS['t_pass'] = 0;
$GLOBALS['t_fail'] = 0;
function t_ok( $name, $cond, $detail = '' ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( ! $cond && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	$GLOBALS[ $cond ? 't_pass' : 't_fail' ]++;
}
global $wpdb;
$sec   = 'Coinsnap_Paywall_Security';
$table = $sec::table();
$ctab  = $sec::core_table();
$core  = coinsnap_paywall_core();

// The state 1.3.3 leaves.
$wpdb->query( "DROP TABLE IF EXISTS {$ctab}" ); // phpcs:ignore
$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore
$sec::install();
$old = array( 'provider' => 'btcpay', 'coinsnap_store_id' => 'CSSTORE', 'coinsnap_api_key' => 'upgrade-key-cs', 'btcpay_url' => 'https://btcpay.upgrade.test/', 'btcpay_store_id' => 'BTCSTORE', 'btcpay_api_key' => 'upgrade-key-btc' );
update_option( 'coinsnap_paywall_options', $old );
update_option( 'coinsnap_paywall_connection_result', array( 'success' => true, 'message' => 'Connection to BTCPay server is successful!' ) );
update_option( 'coinsnap_paywall_db_version', '3' );
delete_option( 'coinsnap_paywall_upgrade_cursor' );
$token = str_repeat( 'd', 64 );
$now   = time();
$rows  = array(
	array( 'upg-paid', 'paid', '2.50', 'EUR', gmdate( 'Y-m-d H:i:s', $now - 3600 ), gmdate( 'Y-m-d H:i:s', $now + 20 * HOUR_IN_SECONDS ) ),
	array( 'upg-open', 'pending', '2.50', 'EUR', null, null ),
	array( 'upg-bad', 'invalid', '2.50', 'EUR', null, null ),
	array( 'upg-late', 'expired', '2.50', 'EUR', null, null ),
	array( 'upg-btc', 'pending', '0.00001000', 'BTC', null, null ),
	array( 'upg-jpy', 'pending', '500', 'JPY', null, null ),
);
foreach ( $rows as $r ) {
	$wpdb->insert( $table, array(
		'invoice_id' => $r[0], 'paywall_id' => 77, 'post_id' => 78, 'token_hash' => hash( 'sha256', $token ), 'provider' => 'btcpay',
		'amount' => $r[2], 'currency' => $r[3], 'duration_hours' => 24, 'status' => $r[1], 'created_at' => gmdate( 'Y-m-d H:i:s', $now - 7200 ),
		'paid_at' => $r[4], 'access_expires' => $r[5],
	) );
}
foreach ( array( 'upg-paid', 'upg-open', 'upg-btc', 'upg-jpy' ) as $id ) {
	delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|' . $id ) );
}
$before_rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY invoice_id", ARRAY_A ); // phpcs:ignore

// The first request after the update.
coinsnap_paywall_maybe_upgrade();

t_ok( 'database version 4 after the update', '4' === get_option( 'coinsnap_paywall_db_version' ) && '4' === $sec::DB_VERSION );
$s = SettingsPage::get_settings_for( $core );
t_ok( 'settings read by core under its names: provider, BTCPay server, store, key; Coinsnap store and key', 'btcpay' === $s['payment_provider'] && 'https://btcpay.upgrade.test' === $s['btcpay_host'] && 'BTCSTORE' === $s['btcpay_store_id'] && 'upgrade-key-btc' === $s['btcpay_api_key'] && 'CSSTORE' === $s['coinsnap_store_id'] && 'upgrade-key-cs' === $s['coinsnap_api_key'], wp_json_encode( array_diff_key( $s, array_flip( array( 'btcpay_api_key', 'coinsnap_api_key' ) ) ) ) );
$o = get_option( 'coinsnap_paywall_options' );
t_ok( 'the 1.3.3 key names are gone (one name per setting)', ! array_key_exists( 'provider', $o ) && ! array_key_exists( 'btcpay_url', $o ) );
t_ok( 'core\'s settings are configured (nothing to re-enter)', SettingsPage::is_configured( $core ) );
t_ok( 'the stored connection test result of 1.3.3 is removed', false === get_option( 'coinsnap_paywall_connection_result' ) );
t_ok( 'the plugin\'s own table is unchanged', $before_rows === $wpdb->get_results( "SELECT * FROM {$table} ORDER BY invoice_id", ARRAY_A ) ); // phpcs:ignore
$crow = function ( $id ) use ( $wpdb, $ctab ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ctab} WHERE payment_invoice_id = %s", $id ), ARRAY_A ); // phpcs:ignore
};
t_ok( 'core\'s table holds every invoice (6 rows)', 6 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ctab}" ) ); // phpcs:ignore
t_ok( 'status mapping: paid -> paid, pending -> unpaid, invalid -> failed, expired -> failed', 'paid' === $crow( 'upg-paid' )['payment_status'] && 'unpaid' === $crow( 'upg-open' )['payment_status'] && 'failed' === $crow( 'upg-bad' )['payment_status'] && 'failed' === $crow( 'upg-late' )['payment_status'] );
t_ok( 'core row: source = paywall, amount, currency, provider, no customer data', 77 === (int) $crow( 'upg-open' )['source_id'] && 2.5 === (float) $crow( 'upg-open' )['amount'] && 'EUR' === $crow( 'upg-open' )['currency'] && 'btcpay' === $crow( 'upg-open' )['payment_provider'] && '' === $crow( 'upg-open' )['customer_email'] && '' === $crow( 'upg-open' )['customer_name'] );

// Outside core's grace day, so only the amount records decide.
update_option( 'coinsnap_core_records_since', time() - 3 * DAY_IN_SECONDS );
$settled = function ( $amount, $currency ) {
	return array( 'status' => 'Settled', 'additionalStatus' => 'None', 'amount' => $amount, 'currency' => $currency );
};
t_ok( 'open EUR invoice: core accepts 2.50 EUR', InvoiceCheck::is_paid( $core, 'upg-open', $settled( '2.50', 'EUR' ), true ) );
t_ok( 'open EUR invoice: core refuses 1.25 EUR and 2.50 USD', ! InvoiceCheck::is_paid( $core, 'upg-open', $settled( '1.25', 'EUR' ), true ) && ! InvoiceCheck::is_paid( $core, 'upg-open', $settled( '2.50', 'USD' ), true ) );
t_ok( 'open BTC invoice of 1.3.3 (in BTC): core accepts 0.00001 BTC, refuses 0.00002 BTC', InvoiceCheck::is_paid( $core, 'upg-btc', $settled( '0.00001', 'BTC' ), true ) && ! InvoiceCheck::is_paid( $core, 'upg-btc', $settled( '0.00002', 'BTC' ), true ) );
t_ok( 'open JPY invoice: core accepts 500 JPY, refuses 50000 JPY', InvoiceCheck::is_paid( $core, 'upg-jpy', $settled( '500', 'JPY' ), true ) && ! InvoiceCheck::is_paid( $core, 'upg-jpy', $settled( '50000', 'JPY' ), true ) );
t_ok( 'no amount record for the paid invoice (nothing left to pay)', false === get_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|upg-paid' ) ) );
$_COOKIE[ $sec::TOKEN_COOKIE ] = $token;
t_ok( 'the visitor who paid before the update still has access (same cookie)', $sec::has_access( 78 ) );
unset( $_COOKIE[ $sec::TOKEN_COOKIE ] );
t_ok( 'another visitor has no access', ! $sec::has_access( 78 ) );

// A second run changes nothing.
$snap = array( get_option( 'coinsnap_paywall_options' ), $wpdb->get_results( "SELECT * FROM {$ctab} ORDER BY id", ARRAY_A ), get_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|upg-open' ) ) ); // phpcs:ignore
update_option( 'coinsnap_paywall_db_version', '3' );
coinsnap_paywall_maybe_upgrade();
t_ok( 'running the update again changes nothing (settings, core rows, amount record)', $snap[0] === get_option( 'coinsnap_paywall_options' ) && $snap[1] === $wpdb->get_results( "SELECT * FROM {$ctab} ORDER BY id", ARRAY_A ) && (array) $snap[2] === array_merge( (array) $snap[2], array_intersect_key( (array) get_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|upg-open' ) ), array( 'amount' => 1, 'currency' => 1 ) ) ) ); // phpcs:ignore
t_ok( 'no database error', '' === (string) $wpdb->last_error, (string) $wpdb->last_error );

// Many open invoices: 500 per request, the version is set only when all have a record.
$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore
for ( $i = 0; $i < 520; $i++ ) {
	$wpdb->insert( $table, array( 'invoice_id' => sprintf( 'bulk%04d', $i ), 'paywall_id' => 77, 'post_id' => 78, 'token_hash' => hash( 'sha256', 'x' ), 'provider' => 'coinsnap', 'amount' => '1.00', 'currency' => 'EUR', 'duration_hours' => 1, 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
}
update_option( 'coinsnap_paywall_db_version', '3' );
coinsnap_paywall_maybe_upgrade();
t_ok( '520 open invoices: after the first request the version is not yet 4 and 500 have a record', '3' === get_option( 'coinsnap_paywall_db_version' ) && is_array( get_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|bulk0499' ) ) ) && false === get_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|bulk0519' ) ) );
coinsnap_paywall_maybe_upgrade();
t_ok( 'after the second request all have a record and the version is 4', '4' === get_option( 'coinsnap_paywall_db_version' ) && is_array( get_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|bulk0519' ) ) ) && false === get_option( 'coinsnap_paywall_upgrade_cursor' ) );

// Clean up what this test made (amount records and rows); the tables stay.
for ( $i = 0; $i < 520; $i++ ) {
	delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_paywall_options|' . sprintf( 'bulk%04d', $i ) ) );
}
$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore
$wpdb->query( "DELETE FROM {$ctab}" ); // phpcs:ignore
echo $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] ? 1 : 0 );
