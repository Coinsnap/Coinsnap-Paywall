<?php
/**
 * WordPress stubs for the plain-PHP tests that run the plugin on the bundled coinsnap-core
 * (vendor/coinsnap/coinsnap-core, the real code). Not a test itself. Adapted from Bitcoin Invoice Form's.
 *
 * A test defines the functions it needs to control (settings, HTTP) BEFORE requiring this file; every stub here
 * is defined only if the test did not. State: $GLOBALS['options'], $GLOBALS['transients'], $GLOBALS['hooks'].
 * Then this file includes the core's own bootstrap and includes/core-functions.php, as the main plugin file does.
 *
 * Legacy mode: a test that sets $GLOBALS['stub_legacy_core'] = true before requiring this file gets the situation
 * of a site where another plugin loaded coinsnap-core 1.0.0 and used one of its classes first (core then runs 1.0.0).
 */
if ( PHP_SAPI !== 'cli' ) {
	exit; // a test: command line only
}
// phpcs:ignoreFile -- test stubs.

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400 ) as $c => $v ) {
	if ( ! defined( $c ) ) {
		define( $c, $v );
	}
}
if ( ! defined( 'COINSNAP_PAYWALL_VERSION' ) ) {
	define( 'COINSNAP_PAYWALL_VERSION', '1.3.3' );
}
if ( ! defined( 'COINSNAP_PAYWALL_FILE' ) ) {
	define( 'COINSNAP_PAYWALL_FILE', dirname( __DIR__ ) . '/coinsnap-paywall.php' );
}
if ( ! defined( 'COINSNAP_PAYWALL_REFERRAL_CODE' ) ) {
	define( 'COINSNAP_PAYWALL_REFERRAL_CODE', 'D72896' );
}
foreach ( array( 'COOKIEPATH' => '/', 'COOKIE_DOMAIN' => '', 'ARRAY_A' => 'ARRAY_A' ) as $c => $v ) {
	if ( ! defined( $c ) ) {
		define( $c, $v );
	}
}
$GLOBALS['options']    = $GLOBALS['options'] ?? array();
$GLOBALS['transients'] = $GLOBALS['transients'] ?? array();
$GLOBALS['hooks']      = $GLOBALS['hooks'] ?? array();
$GLOBALS['stub_upload_dir'] = $GLOBALS['stub_upload_dir'] ?? sys_get_temp_dir() . '/paywall-test-uploads-' . getmypid();

$stubs = array(
	'__'                    => function ( $s, $d = null ) { return $s; },
	'esc_html__'            => function ( $s, $d = null ) { return $s; },
	'esc_html'              => function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); },
	'add_action'            => function ( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][] = array( $cb, $args ); return true; },
	'add_filter'            => function ( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][] = array( $cb, $args ); return true; },
	'remove_action'         => function ( $hook, $cb, $prio = 10 ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $i => $h ) { if ( $h[0] === $cb ) { unset( $GLOBALS['hooks'][ $hook ][ $i ] ); } } return true; },
	'remove_filter'         => function ( $hook, $cb, $prio = 10 ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $i => $h ) { if ( $h[0] === $cb ) { unset( $GLOBALS['hooks'][ $hook ][ $i ] ); } } return true; },
	'do_action'             => function ( $hook, ...$a ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $h ) { call_user_func_array( $h[0], array_slice( $a, 0, $h[1] ) ); } },
	'apply_filters'         => function ( $hook, $value, ...$a ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $h ) { $value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $a ), 0, $h[1] ) ); } return $value; },
	'plugin_dir_path'       => function ( $f ) { return rtrim( dirname( $f ), '/' ) . '/'; },
	'plugin_dir_url'        => function ( $f ) { return 'https://shop.test/wp-content/plugins/' . basename( dirname( $f ) ) . '/'; },
	'plugin_basename'       => function ( $f ) { return basename( (string) $f ); },
	'get_option'            => function ( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['options'] ) ? apply_filters( 'option_' . $k, $GLOBALS['options'][ $k ], $k ) : $d; },
	'update_option'         => function ( $k, $v, $autoload = null ) { $GLOBALS['options'][ $k ] = $v; return true; },
	'delete_option'         => function ( $k ) { unset( $GLOBALS['options'][ $k ] ); return true; },
	'get_transient'         => function ( $k ) { return $GLOBALS['transients'][ $k ] ?? false; },
	'set_transient'         => function ( $k, $v, $ttl = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; },
	'delete_transient'      => function ( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; },
	'home_url'              => function ( $p = '' ) { return 'https://shop.test' . ( '' === $p ? '' : '/' . ltrim( $p, '/' ) ); },
	'get_home_url'          => function () { return 'https://shop.test'; },
	'rest_url'              => function ( $p = '' ) { return 'https://shop.test/wp-json/' . ltrim( $p, '/' ); },
	'get_rest_url'          => function ( $blog = null, $p = '' ) { return 'https://shop.test/wp-json/' . ltrim( $p, '/' ); },
	'wp_json_encode'        => function ( $v, $f = 0 ) { return json_encode( $v, $f ); },
	'wp_parse_url'          => function ( $u, $c = -1 ) { return parse_url( $u, $c ); },
	'sanitize_text_field'   => function ( $s ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s ) ) ) ); },
	'sanitize_textarea_field' => function ( $s ) { return trim( (string) $s ); },
	'sanitize_email'        => function ( $s ) { return trim( (string) $s ); },
	'sanitize_url'          => function ( $s ) { return trim( (string) $s ); },
	'esc_url_raw'           => function ( $s ) { return trim( (string) $s ); },
	'is_email'              => function ( $s ) { return false !== strpos( (string) $s, '@' ); },
	'wp_upload_dir'         => function () { return array( 'basedir' => $GLOBALS['stub_upload_dir'], 'baseurl' => 'https://shop.test/wp-content/uploads' ); },
	'wp_mkdir_p'            => function ( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); },
	'wp_hash'               => function ( $s ) { return hash_hmac( 'md5', (string) $s, 'test-salt' ); },
	'current_time'          => function ( $t ) { return 'mysql' === $t ? gmdate( 'Y-m-d H:i:s' ) : gmdate( $t ); },
	'wp_delete_file'        => function ( $f ) { @unlink( $f ); },
	'get_bloginfo'          => function ( $k ) { return '6.9'; },
	'wp_generate_password'  => function ( $n = 12, $special = true ) { static $i = 0; $i++; return substr( 'abcdefgh' . $i, 0, $n ); },
	'wp_get_referer'        => function () { return 'https://shop.test/pay/'; },
	'determine_locale'      => function () { return 'de_DE'; },
	'is_wp_error'           => function ( $v ) { return $v instanceof WP_Error; },
	'wp_remote_retrieve_response_code' => function ( $r ) { return is_array( $r ) ? $r['response']['code'] : ''; },
	'wp_remote_retrieve_body' => function ( $r ) { return is_array( $r ) ? $r['body'] : ''; },
	'_doing_it_wrong'       => function () {},
	'wp_parse_args'         => function ( $args, $defaults = array() ) { return array_merge( $defaults, is_array( $args ) ? $args : array() ); },
	'wp_doing_ajax'         => function () { return ! empty( $GLOBALS['stub_ajax'] ); },
	'get_current_user_id'   => function () { return empty( $GLOBALS['stub_admin'] ) ? 0 : 1; },
	'current_user_can'      => function ( $cap ) { return ! empty( $GLOBALS['stub_admin'] ); },
	'wp_unslash'            => function ( $v ) { return $v; },
	'wp_strip_all_tags'     => function ( $s ) { return trim( strip_tags( (string) $s ) ); },
	'get_locale'            => function () { return 'en_US'; },
	'is_ssl'                => function () { return false; },
	'set_url_scheme'        => function ( $u ) { return $u; },
);
foreach ( $stubs as $name => $fn ) {
	if ( ! function_exists( $name ) ) {
		$GLOBALS['stub_fn'][ $name ] = $fn;
		eval( 'function ' . $name . '( ...$a ) { return call_user_func_array( $GLOBALS["stub_fn"]["' . $name . '"], $a ); }' );
	}
}
register_shutdown_function( function () {
	$dir = $GLOBALS['stub_upload_dir'];
	if ( is_dir( $dir ) && 0 === strpos( $dir, sys_get_temp_dir() ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
		}
		rmdir( $dir );
	}
} );
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $m;
		public function __construct( $code = '', $message = '' ) { $this->m = $message; }
		public function get_error_message() { return $this->m; }
	}
}

if ( ! empty( $GLOBALS['stub_legacy_core'] ) ) {
	// Another plugin's core 1.0.0 was included first and one of its classes is already loaded.
	define( 'COINSNAP_CORE_VERSION', '1.0.0' );
	define( 'COINSNAP_CORE_PLUGIN_FILE', '/tmp/aaa-old-core/core/coinsnap-core.php' );
	define( 'COINSNAP_CORE_PLUGIN_DIR', '/tmp/aaa-old-core/core/' );
	define( 'COINSNAP_CORE_PLUGIN_URL', 'https://shop.test/wp-content/plugins/aaa-old-core/core/' );
	eval( 'namespace CoinsnapCore; class PluginInstance { public function __construct( array $c ) {} }' );
}

require_once dirname( __DIR__ ) . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php';
require_once dirname( __DIR__ ) . '/includes/core-functions.php';
