<?php
/**
 * The plugin's coinsnap-core instance, the check that the running core can take payments, and the logger.
 *
 * Only one copy of coinsnap-core runs per site: the newest copy bundled by the active Coinsnap plugins, chosen
 * the first time core is used. Call these functions on plugins_loaded or later only, so that every plugin has
 * registered its copy before the choice is made.
 *
 * @package coinsnap-paywall
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'coinsnap_paywall_core' ) ) {
	/**
	 * The plugin's coinsnap-core configuration, created on the first call (never while the main file is included).
	 *
	 * option_key is the option 1.3.3 used (its keys provider/btcpay_url are renamed once by the update, see
	 * Coinsnap_Paywall_Upgrade). The menu slug and the BTCPay callback endpoint are the names 1.3.3 used, so
	 * bookmarks keep working. A BTCPay authorization started with 1.3.3 and finished after the update is not accepted
	 * (core issues its own one-time state): the admin lands on the settings page and clicks again.
	 */
	function coinsnap_paywall_core(): \CoinsnapCore\PluginInstance {
		static $core = null;
		if ( null === $core ) {
			$core = new \CoinsnapCore\PluginInstance(
				array(
					'plugin_name'              => 'Coinsnap Bitcoin Paywall',
					'option_key'               => 'coinsnap_paywall_options',
					'webhook_key'              => 'coinsnap_paywall_webhook',
					'table_suffix'             => 'coinsnap_paywall_payments',
					'source_column'            => 'source_id',
					'rest_namespace'           => 'coinsnap-paywall/v1',
					'menu_slug'                => 'coinsnap_paywall',
					'btcpay_callback_endpoint' => 'paywall-btcpay-settings-callback',
					'btcpay_app_name'          => 'CoinsnapPaywall',
					'log_dir_name'             => 'paywall-logs',
					'log_file_name'            => 'paywall.log',
					// Access is granted only for a Settled invoice; nothing else needs a webhook.
					'webhook_events'           => array( 'Settled' ),
					'referral_code'            => COINSNAP_PAYWALL_REFERRAL_CODE,
					'text_domain'              => 'coinsnap-paywall',
					'plugin_url'               => plugin_dir_url( COINSNAP_PAYWALL_FILE ),
					'plugin_dir'               => plugin_dir_path( COINSNAP_PAYWALL_FILE ),
					'plugin_icon_url'          => '',
					'help_links'               => array(
						array( 'url' => 'https://coinsnap.io/user-guides/wp-bitcoin-paywall-user-guide/', 'label' => 'User Guide' ),
						array( 'url' => 'https://coinsnap.io/en/support/', 'label' => 'Support' ),
						array( 'url' => 'https://app.coinsnap.io', 'label' => 'Coinsnap Dashboard' ),
					),
				)
			);
		}
		return $core;
	}
}

if ( ! function_exists( 'coinsnap_paywall_core_ok' ) ) {
	/**
	 * Whether the running copy of coinsnap-core can take payments for this plugin.
	 *
	 * The plugin needs core 1.3.0 (webhook registrar, amount records with clean-up). An older copy bundled by another
	 * plugin can still run when that plugin used core before this one was loaded; core then shows administrators a
	 * notice naming that plugin. With such a copy no invoice is created, no payment is confirmed, every webhook is
	 * refused, no webhook is registered and core's admin screens are not shown (core 1.0.0 printed the keys).
	 * Access already bought stays: it is read from the plugin's own table.
	 */
	function coinsnap_paywall_core_ok(): bool {
		return function_exists( 'coinsnap_core_usable' )
			&& coinsnap_core_usable()
			&& class_exists( '\\CoinsnapCore\\Webhook\\Registrar' )
			&& method_exists( '\\CoinsnapCore\\Webhook\\InvoiceCheck', 'delete_all' );
	}
}

if ( ! function_exists( 'coinsnap_paywall_logger' ) ) {
	/**
	 * The plugin's log (wp-content/uploads/paywall-logs, core's file name), at the log level saved in the settings.
	 */
	function coinsnap_paywall_logger(): \CoinsnapCore\Util\Logger {
		$settings = \CoinsnapCore\Admin\SettingsPage::get_settings_for( coinsnap_paywall_core() );
		return new \CoinsnapCore\Util\Logger( 'paywall-logs', 'paywall.log', (string) ( $settings['log_level'] ?? 'error' ) );
	}
}
