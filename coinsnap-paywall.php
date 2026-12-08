<?php
/*
 * Plugin Name:        Coinsnap Bitcoin Paywall
 * Plugin URI:         https://coinsnap.io
 * Description:        A plugin for Paywall using Bitcoin and Lightning payments via Coinsnap and BTCPay payment gateways.
 * Version:            1.3.3
 * Author:             Coinsnap
 * Author URI:         https://coinsnap.io/
 * Text Domain:        coinsnap-paywall
 * Domain Path:         /languages
 * Tested up to:        7.1
 * License:             GPL2
 * License URI:         https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

// coinsnap-core, installed with Composer (coinsnap/coinsnap-core) and committed in vendor/. Only the core's own
// bootstrap is included, never Composer's autoloader: when several plugins bundle the core, the bootstrap runs the
// newest copy. Core classes and coinsnap_core_*() are used on plugins_loaded or later only, so that every plugin
// has registered its copy before the choice is made.
require_once __DIR__ . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php';

if(!defined('COINSNAP_SERVER_URL')){define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' );}
if(!defined('COINSNAP_API_PATH')){define( 'COINSNAP_API_PATH', '/api/v1/');}
if(!defined('COINSNAP_SERVER_PATH')){define( 'COINSNAP_SERVER_PATH', 'stores' );}
if ( ! defined( 'COINSNAP_PAYWALL_REFERRAL_CODE' ) ) {
	define( 'COINSNAP_PAYWALL_REFERRAL_CODE', 'D72896' );
}
if ( ! defined( 'COINSNAP_PAYWALL_VERSION' ) ) {
	define( 'COINSNAP_PAYWALL_VERSION', '1.3.3' );
}
if ( ! defined( 'COINSNAP_PAYWALL_PHP_VERSION' ) ) {
	define( 'COINSNAP_PAYWALL_PHP_VERSION', '8.0' );
}
if ( ! defined( 'COINSNAP_PAYWALL_FILE' ) ) {
	define( 'COINSNAP_PAYWALL_FILE', __FILE__ );
}
if(!defined('COINSNAP_CURRENCIES')){
    define( 'COINSNAP_CURRENCIES', array("EUR","USD","SATS","BTC","CAD","JPY","GBP","CHF","RUB") );
}

register_activation_hook( __FILE__, "coinsnap_paywall_activate" );
register_uninstall_hook( __FILE__, 'coinsnap_paywall_uninstall' );
add_action( 'admin_init', 'coinsnap_paywall_php_version' );
add_action( 'plugins_loaded', 'coinsnap_paywall_maybe_upgrade' );
add_action( 'plugins_loaded', 'coinsnap_paywall_boot', 20 );

//  Elementor support in next version
/*
add_action( 'elementor/widgets/widgets_registered', function( $widgets_manager ) {
    require_once __DIR__ . '/includes/class-coinsnap-paywall-elementor-widget.php';
    $widgets_manager->register( new \Coinsnap_Paywall_Elementor_Widget() );
});
*/

function coinsnap_paywall_php_notice() {
	$versionMessage = sprintf(
	/* translators: 1: PHP version, 2: Required PHP version */
		__( 'Cannot activate coinsnap_paywall: Your PHP version is %1$s but Coinsnap Payment plugin requires version %2$s.', 'coinsnap-paywall' ),
		PHP_VERSION,
		'8.0'
	); ?>
  <div class="notice notice-error">
  <p><?php echo esc_html( $versionMessage ); ?></p>
  </div><?php
}

function coinsnap_paywall_php_version() {
	// Ensure the PHP version matches the plugin's minimum requirement (8.0)
	if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
		add_action( 'admin_notices', 'coinsnap_paywall_php_notice' );
		deactivate_plugins( plugin_basename( __FILE__ ) );
	}
}

/**
 * Activation: the plugin's own table only. Activation runs after the other plugins have loaded, possibly on another
 * plugin's older coinsnap-core copy, so core is not called here; the core part runs on the next request
 * (coinsnap_paywall_maybe_upgrade()).
 */
function coinsnap_paywall_activate() {
	Coinsnap_Paywall_Security::install();
}

/** Plugin updates don't run the activation hook: bring the database to this version on the first request after an update (from 1.3.1, 1.3.2, 1.3.3). */
function coinsnap_paywall_maybe_upgrade() {
	Coinsnap_Paywall_Security::maybe_install();
}

/** Webhook routes and the admin side, on plugins_loaded (after every plugin registered its core copy). */
function coinsnap_paywall_boot() {
	Coinsnap_Paywall_Webhook::register();
	Coinsnap_Paywall_Admin::boot();
}

/**
 * Uninstall callback: removes only what this plugin and its coinsnap-core instance created: its two tables and
 * core's payment table of this plugin, its options (settings with the API keys, the webhook record with its secret,
 * versions, flags), core's amount records of this plugin's invoices, its transients, and its log folder
 * (wp-content/uploads/paywall-logs). Paywalls (posts of type paywall-shortcode) are content and stay.
 * Nothing of another plugin is touched: core's records are keyed by this plugin's option name.
 */
function coinsnap_paywall_uninstall() {
	global $wpdb;
	$option_key = 'coinsnap_paywall_options';
	$core_table = $wpdb->prefix . 'coinsnap_paywall_payments';
	$has_core   = $core_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $core_table ) );

	// Core's amount records: delete_all() when the running core has it, and by name in any case (an older core copy
	// may be running at uninstall time, and records may exist for rows of either table).
	if ( function_exists( 'coinsnap_core_usable' ) && coinsnap_core_usable() && method_exists( '\\CoinsnapCore\\Webhook\\InvoiceCheck', 'delete_all' ) ) {
		\CoinsnapCore\Webhook\InvoiceCheck::delete_all( new \CoinsnapCore\PluginInstance( array( 'option_key' => $option_key, 'table_suffix' => 'coinsnap_paywall_payments' ) ) );
	}
	$ids = $has_core ? (array) $wpdb->get_col( $wpdb->prepare( 'SELECT payment_invoice_id FROM %i', $core_table ) ) : array();
	$own = $wpdb->prefix . 'coinsnap_paywall_invoices';
	if ( $own === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $own ) ) ) {
		$ids = array_merge( $ids, (array) $wpdb->get_col( $wpdb->prepare( 'SELECT invoice_id FROM %i', $own ) ) );
	}
	$index = get_option( 'coinsnap_core_inv_index_' . md5( $option_key ) );
	if ( is_array( $index ) ) {
		$ids = array_merge( $ids, array_map( 'strval', array_keys( $index ) ) );
	}
	foreach ( array_unique( array_map( 'strval', $ids ) ) as $invoice_id ) {
		delete_option( 'coinsnap_core_inv_' . md5( $option_key . '|' . $invoice_id ) );
	}
	delete_option( 'coinsnap_core_inv_index_' . md5( $option_key ) );
	delete_option( 'coinsnap_core_inv_legacy_' . md5( $option_key ) );

	$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $wpdb->prefix . 'coinsnap_paywall_access' ) );
	$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $wpdb->prefix . 'coinsnap_paywall_invoices' ) );
	$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $core_table ) );
	foreach ( [ $option_key, 'coinsnap_paywall_connection_result', 'coinsnap_paywall_db_version', 'coinsnap_paywall_security_upgraded_at', 'coinsnap_paywall_webhook', 'coinsnap_paywall_webhook_checked', 'coinsnap_paywall_upgrade_cursor' ] as $option ) {
		delete_option( $option );
	}
	// Transients of this plugin (coinsnap_paywall_*, also core's per-plugin ones, named after the menu slug
	// coinsnap_paywall) and core's SECURITY-line counter of this plugin. Core's shared ones stay.
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_coinsnap_paywall_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_coinsnap_paywall_' ) . '%',
		$wpdb->esc_like( '_transient_coinsnap_core_seclog_' . md5( $option_key ) . '_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_coinsnap_core_seclog_' . md5( $option_key ) . '_' ) . '%'
	) );
	$uploads = wp_upload_dir( null, false );
	$dir     = rtrim( (string) ( $uploads['basedir'] ?? '' ), '/' ) . '/paywall-logs';
	if ( '/paywall-logs' !== $dir && is_dir( $dir ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $file ) {
			if ( $file->isDir() && ! $file->isLink() ) {
				rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				wp_delete_file( $file->getPathname() );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}

// Include the handler classes
require_once plugin_dir_path( __FILE__ ) . 'includes/core-functions.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-coinsnap-paywall-security.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-coinsnap-paywall-upgrade.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-coinsnap-paywall-webhook.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-coinsnap-paywall-admin.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-coinsnap-paywall-scripts.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-coinsnap-paywall-shortcode.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-coinsnap-paywall-post-type.php';

class CoinsnapPaywall {

    public function __construct() {

        // Public: start a payment. The browser sends only the post ID; the server takes the price from the paywall.
        add_action( 'wp_ajax_coinsnap_paywall_create_invoice', [ $this, 'create_invoice' ] );
        add_action( 'wp_ajax_nopriv_coinsnap_paywall_create_invoice', [ $this, 'create_invoice' ] );
        // Old action name, for pages still serving the previous paywall.js from a cache.
        add_action( 'wp_ajax_coinsnap_create_invoice', [ $this, 'create_invoice' ] );
        add_action( 'wp_ajax_nopriv_coinsnap_create_invoice', [ $this, 'create_invoice' ] );

        // Public: the server asks the API about this visitor's own invoices and answers paid yes/no.
        add_action( 'wp_ajax_coinsnap_paywall_check_access', [ $this, 'check_access' ] );
        add_action( 'wp_ajax_nopriv_coinsnap_paywall_check_access', [ $this, 'check_access' ] );

	// Restrict content
	add_filter( 'the_content', [ $this, 'restrict_page_content' ] );
	// Automatic excerpts (REST API, RSS feeds, embeds, archives) are built from the raw content with the
	// shortcode stripped, so the_content above never sees it. Build them from the teaser only.
	add_filter( 'get_the_excerpt', [ $this, 'restrict_excerpt' ], 9, 2 );

        // Admin only (capability and nonce checked in the handlers).
        add_action('wp_ajax_coinsnap_paywall_btcpay_apiurl_handler', [ 'Coinsnap_Paywall_Admin', 'btcpay_url_handler' ]);
        add_action('wp_ajax_coinsnap_paywall_connection_handler', [$this, 'coinsnapConnectionHandler']);
    }

    /**
     * Connection status for the settings page (core's badge) and the paywall meta box: capability and nonce first;
     * the store is asked on the server through coinsnap-core; the browser gets only a line of text.
     */
    public function coinsnapConnectionHandler(){

        $_nonce = filter_input(INPUT_POST,'apiNonce',FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if ( !wp_verify_nonce( $_nonce, 'coinsnap-ajax-nonce' ) || !current_user_can( 'manage_options' ) ) {
            wp_die('Unauthorized!', '', ['response' => 401]);
        }
        if ( ! coinsnap_paywall_core_ok() ) {
            $this->sendJsonResponse(['result' => false, 'message' => __('Coinsnap Bitcoin Paywall: the Coinsnap payment library on this site is too old; no payments are taken.', 'coinsnap-paywall')]);
        }

        $_provider = Coinsnap_Paywall_Security::provider();
        $settings  = \CoinsnapCore\Admin\SettingsPage::get_settings_for( coinsnap_paywall_core() );
        $apiPost   = absint(filter_input(INPUT_POST,'apiPost',FILTER_SANITIZE_NUMBER_INT));
        $currency  = ($apiPost > 0)? (string) get_post_meta($apiPost, '_coinsnap_paywall_currency', true) : '';
        if(!in_array($currency, COINSNAP_CURRENCIES, true)){
            $currency = 'EUR';
        }

        $_message_disconnected = ($_provider !== 'btcpay')?
            __('Coinsnap Bitcoin Paywall: Coinsnap server is disconnected', 'coinsnap-paywall') :
            __('Coinsnap Bitcoin Paywall: BTCPay server is disconnected', 'coinsnap-paywall');
        $_message_connected = ($_provider !== 'btcpay')?
            __('Coinsnap Bitcoin Paywall: Coinsnap server is connected', 'coinsnap-paywall') :
            __('Coinsnap Bitcoin Paywall: BTCPay server is connected', 'coinsnap-paywall');

        if ( ! Coinsnap_Paywall_Security::is_configured() ) {
            $this->sendJsonResponse(['result' => false, 'message' => $_message_disconnected.' ('.__('server URL, store ID or API key is not set', 'coinsnap-paywall').')']);
        }

        try {
            if($_provider === 'btcpay'){
                $storePaymentMethods = \CoinsnapCore\Admin\AjaxHandlers::get_store_payment_methods((string) $settings['btcpay_host'], (string) $settings['btcpay_api_key'], (string) $settings['btcpay_store_id']);
                if (($storePaymentMethods['code'] ?? 0) === 200) {
                    if($storePaymentMethods['result']['onchain'] && !$storePaymentMethods['result']['lightning']){
                        $checkInvoice = \CoinsnapCore\Util\ExchangeRates::check_payment_data(0.0,$currency,'bitcoin','calculation');
                    }
                    elseif($storePaymentMethods['result']['lightning']){
                        $checkInvoice = \CoinsnapCore\Util\ExchangeRates::check_payment_data(0.0,$currency,'lightning','calculation');
                    }
                }
            }
            else {
                $checkInvoice = \CoinsnapCore\Util\ExchangeRates::check_payment_data(0.0,$currency,'coinsnap','calculation');
            }
        }
        catch (\Throwable $e) {
            $this->sendJsonResponse(['result' => false, 'message' => __('Coinsnap Bitcoin Paywall: API connection is not established', 'coinsnap-paywall')]);
        }

        if(isset($checkInvoice) && $checkInvoice['result']){
            $connectionData = __('Min order amount is', 'coinsnap-paywall') .' '. $checkInvoice['min_value'].' '.$currency;
        }
        else {
            $connectionData = __('No payment method is configured', 'coinsnap-paywall');
        }

        $response = ['result' => false,'message' => $_message_disconnected];

        try {
            $this_store = \CoinsnapCore\Util\ProviderFactory::create( coinsnap_paywall_core(), $_provider )->get_store();
            if (($this_store['code'] ?? 0) === 200) {
                $response = ['result' => true,'message' => $_message_connected.' ('.$connectionData.')'];
                // Report only; the webhook is connected by an admin action, never on a status check.
                if ( ! \CoinsnapCore\Webhook\Registrar::is_connected( coinsnap_paywall_core() ) ) {
                    $reason = \CoinsnapCore\Webhook\Registrar::last_error( coinsnap_paywall_core() );
                    $response['message'] .= ' '.__('Webhook: not connected', 'coinsnap-paywall').( $reason !== '' ? ' ('.$reason.')' : '' );
                }
            }
            else {
                $response['message'] .= ' ('.self::storeProblem($this_store).')';
            }
        }
        catch (\Throwable $e) {
            $response['message'] =  __('Coinsnap Bitcoin Paywall: API connection is not established', 'coinsnap-paywall');
        }
        $response['message'] = wp_strip_all_tags( $response['message'] );

        $this->sendJsonResponse($response);
    }

    // Why the store lookup failed, for the admin's status line: "HTTP 401: Unauthorized", or a fixed text
    // when the server could not be reached. Plain text; no key, no store ID.
    public static function connectionProblem(array $store): string {
        $code = (int) ($store['code'] ?? 0);
        if ($code === 0) {
            return __('the payment server could not be reached', 'coinsnap-paywall');
        }
        $reason = (string) ($store['reason'] ?? '');
        return 'HTTP '.$code.($reason !== '' ? ': '.$reason : '');
    }

    /** The same text for coinsnap-core's get_store() answer: its HTTP status and the server's own message. */
    public static function storeProblem(array $store): string {
        return self::connectionProblem(['code' => (int) ($store['code'] ?? 0), 'reason' => Coinsnap_Paywall_Security::api_reason($store['result'] ?? null)]);
    }

    public function sendJsonResponse(array $response): void {
        echo wp_json_encode($response);
        exit();
    }

	/**
	 * Start a payment. Only the post ID is read from the request; price, currency, duration
	 * and the return URL come from the server. Amount or currency fields sent by the browser are ignored.
	 */
	public function create_invoice() {
		$post_id = absint( filter_input( INPUT_POST, 'postId', FILTER_SANITIZE_NUMBER_INT ) );
		$link    = Coinsnap_Paywall_Security::start_payment( $post_id );
		if ( $link === null ) {
			wp_send_json_error( [ 'message' => __( 'Payment could not be started. Please try again later.', 'coinsnap-paywall' ) ] );
		}
		wp_send_json_success( [ 'invoice_url' => $link ] );
	}

	/**
	 * Public status check: returns only paid yes/no for the visitor's own invoices.
	 * Access is granted on the server from the API's answer; the browser just reloads.
	 */
	public function check_access() {
		$post_id = absint( filter_input( INPUT_POST, 'postId', FILTER_SANITIZE_NUMBER_INT ) );
		wp_send_json_success( Coinsnap_Paywall_Security::refresh_access( $post_id ) );
	}

	public function restrict_page_content( $content ) {
		if ( strpos( (string) $content, '[paywall_payment' ) === false ) {
			return $content;
		}
		$has_access = Coinsnap_Paywall_Security::has_access( (int) get_the_ID() );
		return $this->process_native_content( $content, $has_access );
	}

	/**
	 * An automatic excerpt of a paywalled post uses only the text before the paywall,
	 * unless the visitor has access. A hand-written excerpt is left as the author wrote it.
	 */
	public function restrict_excerpt( $excerpt, $post = null ) {
		$post = get_post( $post );
		if ( ! $post || trim( (string) $excerpt ) !== '' || post_password_required( $post ) ) {
			return $excerpt;
		}
		$content = (string) $post->post_content;
		$pos     = strpos( $content, '[paywall_payment' );
		if ( $pos === false || Coinsnap_Paywall_Security::has_access( (int) $post->ID ) ) {
			return $excerpt;
		}
		$teaser = excerpt_remove_blocks( strip_shortcodes( substr( $content, 0, $pos ) ) );
		$teaser = wp_strip_all_tags( str_replace( ']]>', ']]&gt;', $teaser ) );
		$more   = (string) apply_filters( 'excerpt_more', ' [&hellip;]' );
		$teaser = wp_trim_words( $teaser, (int) apply_filters( 'excerpt_length', 55 ), $more );
		// Never return an empty excerpt: wp_trim_excerpt() would then build it from the full content.
		if ( trim( $teaser ) === '' ) {
			$teaser = trim( wp_strip_all_tags( $more ) ) !== '' ? trim( $more ) : '&hellip;';
		}
		return $teaser;
	}

	private function process_native_content( $content, $has_access ) {
		if ( strpos( $content, '[paywall_payment' ) !== false ) {
			if ( $has_access ) {
				$content = preg_replace( '/\[paywall_payment[^\]]*\]/', '', $content );

				return $content;
			} else {
				// Restrict content and show paywall up to the shortcode
				$parts           = explode( '[paywall_payment', $content );
				$shortcode_parts = explode( ']', $parts[1], 2 );
				$shortcode       = '[paywall_payment' . $shortcode_parts[0] . ']';

				return $parts[0] . $shortcode;
			}
		}

		return $content; // Return as-is if no shortcode
	}
}

new CoinsnapPaywall();
