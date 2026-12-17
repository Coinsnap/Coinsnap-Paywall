<?php
/**
 * Static checks of the release (plain PHP, no WordPress):
 *   php tests/static-checks-test.php
 *
 * The guide's search checks (BRIEF step 4, guide "Test before release", rules 6.1, 6.4, 6.10, 6.11) and the release
 * metadata rows of the parity ledger (13.1, 14.12, 14.14, 14.15, 6.12), over the plugin's own files: the main file,
 * includes/, assets/js/, uninstall.php if present; never vendor/ or tests/.
 */
if ( PHP_SAPI !== 'cli' ) {
	exit; // a test: command line only
}

$GLOBALS['t_pass'] = 0;
$GLOBALS['t_fail'] = 0;

function t( string $name, bool $ok, string $detail = '' ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( ! $ok && '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	$GLOBALS[ $ok ? 't_pass' : 't_fail' ]++;
}

$root  = dirname( __DIR__ );
$files = array_merge(
	array( $root . '/coinsnap-paywall.php' ),
	glob( $root . '/includes/*.php' ) ?: array(),
	glob( $root . '/assets/js/*.js' ) ?: array(),
	is_file( $root . '/uninstall.php' ) ? array( $root . '/uninstall.php' ) : array()
);
$php = array_values( array_filter( $files, function ( $f ) { return '.php' === substr( $f, -4 ); } ) );
$js  = array_values( array_filter( $files, function ( $f ) { return '.js' === substr( $f, -3 ); } ) );
t( 'there are plugin files to check (' . count( $php ) . ' PHP, ' . count( $js ) . ' JS)', count( $php ) >= 5 && count( $js ) >= 2 );

/** Source without comments, so a rule named in a comment is not a hit. */
function code_of( string $file ): string {
	$src = (string) file_get_contents( $file );
	if ( '.php' !== substr( $file, -4 ) ) {
		return (string) preg_replace( '#/\*.*?\*/|(?<![:"\'])//[^\n]*#s', '', $src );
	}
	$out = '';
	foreach ( token_get_all( $src ) as $tok ) {
		if ( is_array( $tok ) && in_array( $tok[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$out .= is_array( $tok ) ? $tok[1] : $tok;
	}
	return $out;
}

/** Files (relative) whose code matches $re. */
function hits( array $files, string $re ): array {
	$out = array();
	foreach ( $files as $f ) {
		if ( preg_match( $re, code_of( $f ) ) ) {
			$out[] = substr( $f, strlen( dirname( __DIR__ ) ) + 1 );
		}
	}
	return $out;
}

$all = array_merge( $php, $js );

// 6.11 / 9.6f: no debug output.
$h = hits( $all, '/\b(print_r|var_dump|var_export|debug_zval_dump|debug_print_backtrace)\s*\(|console\.(log|debug|dir|trace)\s*\(/' );
t( '6.11: no print_r, var_dump, var_export, console.log or similar in shipped code', array() === $h, implode( ', ', $h ) );
// 6.1 / 9.6a: nothing is unserialized.
$h = hits( $php, '/\bunserialize\s*\(|\bmaybe_unserialize\s*\(/' );
t( '6.1: no unserialize() or maybe_unserialize()', array() === $h, implode( ', ', $h ) );
// 9.5a: no CORS header.
$h = hits( $all, '/Access-Control-Allow-Origin/i' );
t( '9.5a: no Access-Control-Allow-Origin header is sent', array() === $h, implode( ', ', $h ) );
// 9.4d: no PHP session.
$h = hits( $php, '/\bsession_(start|id)\s*\(/' );
t( '9.4d: no session_start() or session_id()', array() === $h, implode( ', ', $h ) );
// Guide: TLS checks stay on.
$h = hits( $php, '/sslverify[\'"]?\s*=>\s*false|CURLOPT_SSL_VERIFY(PEER|HOST)/i' );
t( 'guide: sslverify is never switched off', array() === $h, implode( ', ', $h ) );
// 6.3: nothing is built from the Host header or the server name.
$h = hits( $php, '/HTTP_HOST|SERVER_NAME|HTTP_X_FORWARDED_HOST/' );
t( '6.3: no URL is built from HTTP_HOST, SERVER_NAME or X-Forwarded-Host', array() === $h, implode( ', ', $h ) );
// Fix 1 / 6.4: no shared webhook secret option.
$h = hits( $php, '/coinsnap_webhook_secret/' );
t( 'Fix 1 / 6.4: the shared option coinsnap_webhook_secret is not used', array() === $h, implode( ', ', $h ) );
// 6.4: every option, transient and table name the plugin writes starts with coinsnap_paywall_.
$names = array();
foreach ( $php as $f ) {
	preg_match_all( '/\b(?:add|update|delete|get)_(?:option|transient|site_option)\s*\(\s*[\'"]([^\'"]+)[\'"]/', code_of( $f ), $m );
	$names = array_merge( $names, $m[1] );
	preg_match_all( '/const\s+\w+\s*=\s*[\'"](coinsnap_[a-z_]+)[\'"]/', code_of( $f ), $m );
	$names = array_merge( $names, $m[1] );
}
$foreign = array_values( array_unique( array_filter( $names, function ( $n ) {
	return 0 !== strpos( $n, 'coinsnap_paywall_' ) && 0 !== strpos( $n, 'coinsnap_initiated_' ) && 0 !== strpos( $n, 'coinsnap_core_inv_' ) && 'active_plugins' !== $n;
} ) ) );
t( '6.4: every literal option/transient name the plugin uses is its own (coinsnap_paywall_…, or core\'s per-plugin amount records)', array() === $foreign, implode( ', ', $foreign ) );
// 6.10: no discounts.
$h = hits( $all, '/discount/i' );
t( '6.10: no payment-method discount exists (nothing named discount)', array() === $h, implode( ', ', $h ) );
// Guide "Test before release": secrets and prices are not handed to the browser.
$h = hits( $js, '/api_?key|apiKey|secret|store_?id|storeId|\bprice\b\s*:/i' );
t( 'guide: the JavaScript reads no API key, secret, store ID and sends no price', array() === $h, implode( ', ', $h ) );
$h = hits( $php, '/wp_localize_script\s*\([^;]*(api_key|apiKey|secret|store_id|storeId)/is' );
t( 'guide: wp_localize_script() hands no key, secret or store ID to the browser', array() === $h, implode( ', ', $h ) );
// 9.5e: messages from the server are written with .text(), never .html().
$h = hits( $js, '/\.html\s*\(\s*[a-zA-Z_]/' );
t( '9.5e: no .html( <variable> ) in the plugin\'s JavaScript (messages are written with .text())', array() === $h, implode( ', ', $h ) );
// Fix 5: SQL with values goes through $wpdb->prepare().
$bad = array();
foreach ( $php as $f ) {
	$code = code_of( $f );
	if ( preg_match_all( '/\$wpdb->(query|get_var|get_row|get_results|get_col)\s*\(\s*([^;]*);/s', $code, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $call ) {
			$arg = $call[2];
			if ( false === strpos( $arg, 'prepare' ) && preg_match( '/\$(?!wpdb->prefix|table\b|tbl\b|core_table\b|wpdb->options)\w+/', preg_replace( '/\{\$[a-z_]+\}/', '', $arg ) ) ) {
				$bad[] = basename( $f ) . ': ' . trim( substr( preg_replace( '/\s+/', ' ', $call[0] ), 0, 90 ) );
			}
		}
	}
}
t( 'Fix 5: every query with a value in it uses $wpdb->prepare()', array() === $bad, implode( ' | ', $bad ) );

// Release metadata: 13.1, 14.12, 14.14, 14.15, 6.12 (this work does not change the version: no bump, no tag).
$main   = (string) file_get_contents( $root . '/coinsnap-paywall.php' );
$readme = (string) file_get_contents( $root . '/readme.txt' );
$md     = is_file( $root . '/README.md' ) ? (string) file_get_contents( $root . '/README.md' ) : '';
preg_match( '/^\s*\*\s*Version:\s*(\S+)/mi', $main, $v );
preg_match( "/define\(\s*'COINSNAP_PAYWALL_VERSION',\s*'([^']+)'/", $main, $c );
preg_match( '/^Stable tag:\s*(\S+)/mi', $readme, $s );
t( '13.1: header Version, COINSNAP_PAYWALL_VERSION and readme Stable tag agree', isset( $v[1], $c[1], $s[1] ) && $v[1] === $c[1] && $c[1] === $s[1], ( $v[1] ?? '?' ) . ' / ' . ( $c[1] ?? '?' ) . ' / ' . ( $s[1] ?? '?' ) );
t( '6.12 / BRIEF: the version is the released 1.3.4 (this branch bumps nothing)', '1.3.4' === ( $v[1] ?? '' ) );
preg_match( '/^\s*\*\s*Tested up to:\s*(\S+)/mi', $main, $tu );
preg_match( '/^Tested up to:\s*(\S+)/mi', $readme, $tr );
t( '14.12: Tested up to 7.2 in readme.txt only (Plugin Check refuses it in the plugin header)', ! isset( $tu[1] ) && '7.2' === ( $tr[1] ?? '' ) );
t( '14.12: README.md names Tested up to 7.2', '' === $md || (bool) preg_match( '/Tested (up to|with)[^\n]*7\.2/i', $md ) );
t( '14.14 / 14.15: readme.txt has the 1.3.3 and 1.3.2 changelog entries', (bool) preg_match( '/^=\s*1\.3\.3\b[^\n]*=/m', $readme ) && (bool) preg_match( '/^=\s*1\.3\.2\b[^\n]*=/m', $readme ) );
t( '14.11: the plugin header has no "Network: true"', ! preg_match( '/^\s*\*\s*Network:\s*true/mi', $main ) );

echo $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
