#!/bin/bash
# Security rows of the parity ledger that had no test (tests/../_shared/parity/Coinsnap-Paywall.md, "none" rows),
# checked through the plugin's public surface only: the visitor's AJAX actions, the post page and the REST API, the
# admin screens and actions over HTTP as an administrator and as a subscriber, the BTCPay "Connect" callback URL,
# the webhook URLs, and what the site sends to the payment servers and writes to its logs.
#
# THROWAWAY TEST SITES ONLY: it overwrites this plugin's settings, creates users and posts and starts payments.
# It refuses to run unless COINSNAP_PAYWALL_TEST_SITE=1 is set in the environment.
#
#   COINSNAP_PAYWALL_TEST_SITE=1 BASE=http://localhost:8483 WP=/path/to/wp-cli-wrapper [ADMIN_USER=admin ADMIN_PASS=admin] \
#     /bin/bash tests/security-rows-test.sh
#
# WP is a command that runs wp-cli against the same site (e.g. a docker run ... wp wrapper). The site needs these
# mu-plugins: _shared/fake-coinsnap-mu-plugin.php (Coinsnap: store STORE1, key TESTKEY_abcd1234), and from
# tests/fixtures/mu/: fake-btcpay-mu-plugin.php (BTCPay at https://btcpay.fake.test, store BTCSTORE1) and
# net-guard-mu-plugin.php (records every outgoing request, blocks everything else); and WP_DEBUG_LOG on.
# Works on 1.3.3 (main) and on the version built on coinsnap-core: where the two differ in a name (settings field
# names, the settings page slug, where the log is written), the test looks the name up instead of assuming it.
# bash 3.2-safe.

[ "${COINSNAP_PAYWALL_TEST_SITE:-}" = "1" ] || { echo "FAIL refused: set COINSNAP_PAYWALL_TEST_SITE=1 (throwaway test sites only)"; echo "0 passed, 1 failed"; exit 1; }
BASE=${BASE:?BASE=http://site} ; WP=${WP:?WP=wp-cli wrapper}
ADMIN_USER=${ADMIN_USER:-admin}; ADMIN_PASS=${ADMIN_PASS:-admin}
PASS=0; FAIL=0
t() { if [ "$2" = "0" ]; then echo "PASS $1"; PASS=$((PASS + 1)); else echo "FAIL $1${3:+ -- $3}"; FAIL=$((FAIL + 1)); fi; }
yes_if() { if "$@"; then echo 0; else echo 1; fi; }
has() { printf '%s' "$1" | grep -q -e "$2"; }
hasnt() { ! printf '%s' "$1" | grep -q -e "$2"; }
jget() { php -r '$j = json_decode(stream_get_contents(STDIN), true); $v = '"$1"'; echo is_scalar($v) || $v === null ? (string) $v : json_encode($v);'; }
# Helpers with case/parentheses live here, never inside a quoted $( ... ) (bash 3.2 misparses those).
all_non2xx() { for c in $1; do case $c in 2*) return 1;; esac; done; return 0; }
only_store_perms() { [ -n "$1" ] || return 1; for p in $1; do case $p in btcpay.store.*) ;; *) return 1;; esac; done; has "$1" btcpay.store.cancreateinvoice && has "$1" btcpay.store.canviewinvoices; }
both() { local a=(); while [ "$1" != "--" ]; do a+=("$1"); shift; done; shift; "${a[@]}" && "$@"; }
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
MARK=SECROWSPAIDMARKER

wpq() { "$WP" "$@" 2>/dev/null; }
php_eval() { wpq eval "$1"; }
opt() { wpq option get coinsnap_paywall_options --format=json; }
# A setting under its 1.3.3 name or its coinsnap-core name, whichever the site uses.
setting() { if [ "$NEWCORE" = 1 ]; then opt | jget '$j["'"$1"'"] ?? ""'; else opt | jget '$j["'"$2"'"] ?? ""'; fi; }
configure() { # configure coinsnap|btcpay [btcpay key]: under the names the running version reads
  local json pk hk
  if [ "$NEWCORE" = 1 ]; then pk=payment_provider; hk=btcpay_host; else pk=provider; hk=btcpay_url; fi
  json='{"'"$pk"'":"'"$1"'","coinsnap_store_id":"STORE1","coinsnap_api_key":"TESTKEY_abcd1234","'"$hk"'":"https://btcpay.fake.test","btcpay_store_id":"BTCSTORE1","btcpay_api_key":"'"${2:-BTCKEY_fake5678}"'"}'
  wpq option update coinsnap_paywall_options "$json" --format=json >/dev/null
}
# A request to a payment server (WordPress's own update checks to api.wordpress.org are not counted).
PROV='in_array($r[1], array("app.coinsnap.io", "btcpay.fake.test", "other.fake.test", "evil.example"), true)'
http_log() { wpq option get e2e_http_log --format=json; }
http_count() { http_log | jget 'is_array($j) ? count($j) : 0'; }
# Requests since entry $1 that match a PHP condition on $r = [method, host, path, sha1(key), body url].
http_since() { http_log | jget 'is_array($j) ? count(array_filter(array_slice($j, '"$1"'), function ($r) { return '"$2"'; })) : 0'; }
login() { curl -s -c "$2" -b "$2" -o /dev/null "$BASE/wp-login.php"; curl -s -c "$2" -b "$2" -o /dev/null --data-urlencode "log=$1" --data-urlencode "pwd=$3" -d 'wp-submit=Log+In&testcookie=1' "$BASE/wp-login.php"; }
ajax() { local jar=$1; shift; curl -s -c "$jar" -b "$jar" "$BASE/wp-admin/admin-ajax.php" "$@"; }
start() { ajax "$2" -d action=coinsnap_paywall_create_invoice -d postId="$1"; }
check() { ajax "$2" -d action=coinsnap_paywall_check_access -d postId="$1"; }
reads() { curl -sL -b "$2" "$BASE/?p=$1" | grep -c "$MARK"; }
inv_of() { printf '%s' "$1" | jget '$j["data"]["invoice_url"] ?? ""' | sed 's#.*/##'; }
settle() { # settle coinsnap|btcpay <invoice id> [php code changing $x, the invoice]
  local opt=fake_invoices; [ "$1" = btcpay ] && opt=fake_btc_invoices
  php_eval "\$i = get_option('$opt'); \$x = \$i['$2']; \$x['status'] = 'Settled'; ${3:-} \$i['$2'] = \$x; update_option('$opt', \$i);"
}
# Everything the plugin logged: lines of the PHP/WordPress debug log naming the plugin, and its own log files.
plugin_log() {
  php_eval '$d = defined("WP_DEBUG_LOG") && is_string(WP_DEBUG_LOG) ? WP_DEBUG_LOG : WP_CONTENT_DIR . "/debug.log";
    foreach (preg_split("/\n/", (string) @file_get_contents($d)) as $l) { if (false !== strpos($l, "coinsnap-paywall") || false !== strpos($l, "paywall")) echo $l, "\n"; }
    $u = wp_upload_dir(null, false); foreach ((array) glob($u["basedir"] . "/paywall-logs/*.log*") as $f) { echo (string) file_get_contents($f); }'
}
# PHP errors, warnings and notices logged since byte $1 of the debug log (WordPress's own update checks left out).
php_problems_since() { debug_tail_from "$1" | grep -E 'PHP (Fatal|Warning|Notice|Deprecated)' | grep -v -e wp_version_check -e wp_update_ -e 'WordPress could not establish'; }
debug_tail_from() { php_eval '$d = defined("WP_DEBUG_LOG") && is_string(WP_DEBUG_LOG) ? WP_DEBUG_LOG : WP_CONTENT_DIR . "/debug.log"; $s = (string) @file_get_contents($d); echo substr($s, '"$1"');'; }
debug_size() { php_eval '$d = defined("WP_DEBUG_LOG") && is_string(WP_DEBUG_LOG) ? WP_DEBUG_LOG : WP_CONTENT_DIR . "/debug.log"; echo (int) @filesize($d);'; }
page_slug() { # the plugin's settings page as an administrator sees it (1.3.3: coinsnap_paywall; core: coinsnap_paywall too)
  echo "admin.php?page=coinsnap_paywall"
}
settings_form() { curl -s -b "$ADMIN" "$BASE/wp-admin/$(page_slug)"; }
# Field name in the settings form: the first of the given keys that the form has.
field() { local html=$1; shift; for k in "$@"; do if has "$html" "coinsnap_paywall_options\[$k\]"; then echo "$k"; return; fi; done; echo "$1"; }
hidden() { printf '%s' "$1" | grep -o -E "name=['\"]$2['\"] value=['\"][^'\"]*" | head -1 | sed -E "s/.*value=['\"]//"; }
# The nonce the plugin's admin script gets (1.3.3: coinsnap_paywall_ajax; on coinsnap-core: CoinsnapCoreAdmin).
ajax_nonce() { printf '%s' "$1" | grep -o -E '(coinsnap_paywall_ajax|CoinsnapCoreAdmin) = \{[^}]*\}' | grep -o '"nonce":"[0-9a-f]*"' | head -1 | cut -d'"' -f4; }
save_settings() { # save_settings <form html> <name=value>... : submit the settings form as it is (keys empty), with changes; prints the HTTP status (302 = saved)
  local html=$1; shift
  local nonce page; nonce=$(hidden "$html" _wpnonce); page=$(hidden "$html" option_page)
  local args=""; for kv in "$@"; do args="$args --data-urlencode coinsnap_paywall_options[${kv%%=*}]=${kv#*=}"; done
  # shellcheck disable=SC2086
  curl -s -b "$ADMIN" -c "$ADMIN" -o /dev/null -w '%{http_code}' "$BASE/wp-admin/options.php" --data-urlencode "option_page=$page" \
    --data-urlencode "_wpnonce=$nonce" --data-urlencode "_wp_http_referer=/wp-admin/$(page_slug)" -d action=update $args
}

echo "== setup"
# Which version runs: 1.3.3 stores provider/btcpay_url, the coinsnap-core version payment_provider/btcpay_host.
NEWCORE=$(php_eval 'echo function_exists("coinsnap_paywall_core") ? 1 : 0;')
echo "INFO plugin on coinsnap-core: $NEWCORE"
wpq option delete e2e_http_log e2e_http_throw e2e_webhook_list e2e_refuse_invoice fake_api_down fake_btcpay_down >/dev/null
configure coinsnap
wpq user create secrows_sub secrows_sub@example.test --role=subscriber --user_pass=sub-pass-test >/dev/null || wpq user update secrows_sub --user_pass=sub-pass-test >/dev/null
ADMIN=$TMP/admin; SUB=$TMP/sub
login "$ADMIN_USER" "$ADMIN" "$ADMIN_PASS"; login secrows_sub "$SUB" sub-pass-test
PW=$(wpq post create --post_type=paywall-shortcode --post_status=publish --post_title='Rows wall' --porcelain)
wpq post meta update "$PW" _coinsnap_paywall_price 2.5 >/dev/null; wpq post meta update "$PW" _coinsnap_paywall_currency EUR >/dev/null; wpq post meta update "$PW" _coinsnap_paywall_duration 24 >/dev/null
POST=$(wpq post create --post_status=publish --post_title='Rows post' --post_content="Teaser words. [paywall_payment id=\"$PW\"] $MARK paid words." --porcelain)
echo "paywall $PW, post $POST"

echo "== 9.1d / 9.1e / core 1.1.0 'API key fields': keys never printed; an empty key field keeps the stored key"
HTML=$(settings_form)
t '9.1d: the settings page holds no saved API key' "$(yes_if both hasnt "$HTML" TESTKEY_abcd1234 -- hasnt "$HTML" BTCKEY_fake5678)"
t '9.1d: the settings page shows that a key is saved (its last 4 characters only)' "$(yes_if has "$HTML" '1234')"
EDIT=$(curl -s -b "$ADMIN" "$BASE/wp-admin/post.php?post=$PW&action=edit")
t '9.1e: the paywall edit page source holds no API key or store-bound secret' "$(yes_if sh -c '! printf "%s" "$0" | grep -q -e TESTKEY_abcd1234 -e BTCKEY_fake5678' "$EDIT")"
t '9.1e: the edit page did render (paywall meta box present)' "$(yes_if has "$EDIT" 'coinsnap_paywall_price')"
FRONT=$(curl -sL "$BASE/?p=$POST")
t '9.1e: the paywalled post page source holds no key, store ID, price field for the browser' "$(yes_if sh -c '! printf "%s" "$0" | grep -q -e TESTKEY_abcd1234 -e BTCKEY_fake5678 -e STORE1 -e "data-price"' "$FRONT")"
C=$(save_settings "$HTML" "$(field "$HTML" payment_provider provider)=coinsnap" coinsnap_store_id=STORE1 coinsnap_api_key= btcpay_api_key=)
K1=$(setting coinsnap_api_key coinsnap_api_key); K2=$(setting btcpay_api_key btcpay_api_key)
t "9.1d: saving the form with empty key fields (HTTP $C, 302 = saved) keeps both stored keys" "$(yes_if test "$C" = 302 -a "$K1" = TESTKEY_abcd1234 -a "$K2" = BTCKEY_fake5678)" "$(opt)"
configure coinsnap

echo "== 9.6h / 6.14: a new BTCPay server URL with the key field empty drops the stored key; the key never goes to the new server"
HTML=$(settings_form); N0=$(http_count)
HF=$(field "$HTML" btcpay_host btcpay_url)
C=$(save_settings "$HTML" "$(field "$HTML" payment_provider provider)=btcpay" "$HF=https://other.fake.test" btcpay_store_id=BTCSTORE1 btcpay_api_key=)
KSHA=$(printf '%s' BTCKEY_fake5678 | shasum | cut -d' ' -f1)
K2=$(setting btcpay_api_key btcpay_api_key); HO=$(setting btcpay_host btcpay_url | sed 's#/$##')
t "9.6h: after saving a new BTCPay URL with the key field empty (HTTP $C, 302 = saved), no BTCPay key is stored" "$(yes_if test "$C" = 302 -a -z "$K2" -a "$HO" = https://other.fake.test)" "$(opt)"
NK=$(http_since "$N0" '$r[1] === "other.fake.test" || ( $r[1] !== "btcpay.fake.test" && $r[3] === "'"$KSHA"'" )')
t '9.6h: no request carried the old key to the new server' "$(yes_if test "$NK" = 0)"
configure coinsnap

echo "== 9.1f / 9.6b / 6.5: admin actions refuse a subscriber and a missing nonce, before any API call"
N0=$(http_count)
R1=$(ajax "$SUB" -d action=coinsnap_paywall_connection_handler -d apiNonce=x)
R2=$(ajax "$SUB" -d action=coinsnap_paywall_btcpay_apiurl_handler -d host=https://btcpay.fake.test -d apiNonce=x)
R3=$(ajax "$ADMIN" -d action=coinsnap_paywall_connection_handler)
R4=$(ajax "$ADMIN" -d action=coinsnap_paywall_btcpay_apiurl_handler -d host=https://btcpay.fake.test)
t '6.5: subscriber: connection check gives no connection result' "$(yes_if sh -c '! printf "%s" "$0" | grep -q "\"result\":true"' "$R1")" "$R1"
t '6.5: subscriber: BTCPay URL handler gives no authorize URL' "$(yes_if sh -c '! printf "%s" "$0" | grep -q "api-keys"' "$R2")" "$R2"
t '6.5: administrator without nonce: both refused' "$(yes_if sh -c '! printf "%s%s" "$0" "$1" | grep -q -e "\"result\":true" -e "api-keys"' "$R3" "$R4")" "$R3 / $R4"
NR=$(http_since "$N0" "$PROV")
t '6.5: none of the four refused calls reached a payment server' "$(yes_if test "$NR" = 0)"
SP=$(curl -s -b "$SUB" "$BASE/wp-admin/$(page_slug)")
t '9.1f: logged-in subscriber cannot open the settings page' "$(yes_if hasnt "$SP" 'coinsnap_paywall_options\[')"

echo "== 9.7c / 9.1c / v132 F: BTCPay Connect asks for store permissions of one store; the callback takes only the saved server and a one-time state"
HTML=$(settings_form)
NONCE=$(ajax_nonce "$HTML")
W=$(ajax "$ADMIN" -d action=coinsnap_paywall_btcpay_apiurl_handler -d host=https://btcpay.fake.test -d apiNonce="$NONCE")
AUTH=$(printf '%s' "$W" | jget '$j["data"]["url"] ?? ""')
PERMS=$(printf '%s' "$AUTH" | php -r '$q = (string) parse_url(stream_get_contents(STDIN), PHP_URL_QUERY); $p = array(); foreach (explode("&", $q) as $kv) { $a = explode("=", $kv, 2); if ($a[0] === "permissions") $p[] = urldecode($a[1] ?? ""); } echo implode(" ", $p);')
echo "INFO permissions asked: $PERMS"
t '9.7c: the wizard sends the admin to BTCPay api-keys/authorize with strict=true and selectiveStores=true' "$(yes_if sh -c 'printf "%s" "$0" | grep -q "^https://btcpay.fake.test/api-keys/authorize?" && printf "%s" "$0" | grep -q "strict=true" && printf "%s" "$0" | grep -q "selectiveStores=true"' "$AUTH")" "$W"
t '9.7c: only store permissions are asked, including create and view invoices; nothing server-wide' "$(yes_if only_store_perms "$PERMS")"
CB=$(printf '%s' "$AUTH" | php -r '$q = (string) parse_url(stream_get_contents(STDIN), PHP_URL_QUERY); foreach (explode("&", $q) as $kv) { $a = explode("=", $kv, 2); if ($a[0] === "redirect") echo urldecode($a[1] ?? ""); }')
echo "INFO callback URL: $(printf '%s' "$CB" | sed 's/state=[A-Za-z0-9]*/state=<state>/')"
t 'F: the authorize URL carries a callback URL with a state' "$(yes_if has "$CB" 'state=')"
N0=$(http_count)
C=$(curl -s -o /dev/null -w '%{http_code}' "$CB" -d apiKey=BTCKEY_fake5678 -d btcpay_url=https://evil.example -d host=https://evil.example -d btcpay_host=https://evil.example -d 'permissions[]=unrestricted' -d storeId=EVILSTORE)
K2=$(setting btcpay_api_key btcpay_api_key); ST=$(setting btcpay_store_id btcpay_store_id); PR=$(setting payment_provider provider)
t "v132 F: callback saves the key and the store BTCPay reports (HTTP $C)" "$(yes_if test "$K2" = BTCKEY_fake5678 -a "$ST" = BTCSTORE1 -a "$PR" = btcpay)" "$(opt)"
HO=$(setting btcpay_host btcpay_url | sed 's#/$##'); NE=$(http_since "$N0" '$r[1] === "evil.example"')
t '9.1c: the callback used the BTCPay server the admin entered, not one from the request' "$(yes_if test "$HO" = https://btcpay.fake.test -a "$NE" = 0)"
configure coinsnap; BEFORE=$(opt)
C=$(curl -s -o /dev/null -w '%{http_code}' "$CB" -d apiKey=BTCKEY_fake5678)
NOW=$(opt)
t "v132 F: the same state works only once (HTTP $C on reuse, nothing changed)" "$(yes_if test "$NOW" = "$BEFORE")"
C=$(curl -s -o /dev/null -w '%{http_code}' "$(printf '%s' "$CB" | sed 's/state=[A-Za-z0-9]*/state=madeup0123456789/')" -d apiKey=BTCKEY_unrestricted -d 'permissions[]=unrestricted')
NOW=$(opt)
t "v132 F: callback without a valid state changes nothing (HTTP $C)" "$(yes_if test "$NOW" = "$BEFORE")"
C=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/?paywall-btcpay-settings-callback=1" -d apiKey=BTCKEY_fake5678)
NOW=$(opt)
t "v132 F: callback without any state changes nothing (HTTP $C)" "$(yes_if test "$NOW" = "$BEFORE")"
HTML=$(settings_form); NONCE=$(ajax_nonce "$HTML")
W=$(ajax "$ADMIN" -d action=coinsnap_paywall_btcpay_apiurl_handler -d host=https://btcpay.fake.test -d apiNonce="$NONCE")
CB=$(printf '%s' "$W" | jget '$j["data"]["url"] ?? ""' | php -r '$q = (string) parse_url(stream_get_contents(STDIN), PHP_URL_QUERY); foreach (explode("&", $q) as $kv) { $a = explode("=", $kv, 2); if ($a[0] === "redirect") echo urldecode($a[1] ?? ""); }')
configure coinsnap; BEFORE=$(opt)
curl -s -o /dev/null "$CB" -d apiKey=BTCKEY_unrestricted
K2=$(setting btcpay_api_key btcpay_api_key); PR=$(setting payment_provider provider)
t 'v132 F: an unrestricted key is refused, nothing saved' "$(yes_if test "$K2" = BTCKEY_fake5678 -a "$PR" = coinsnap)" "$(opt)"
configure coinsnap

echo "== 9.5c / 12.4 (settings save): the admin sees fixed texts and HTTP codes, never WordPress error text or the key"
HTML=$(settings_form)
C1=$(save_settings "$HTML" "$(field "$HTML" payment_provider provider)=coinsnap" coinsnap_store_id=STORE1 coinsnap_api_key=WRONGKEY_9999)
P1=$(settings_form)
wpq option update fake_api_down 1 >/dev/null
C2=$(save_settings "$P1" "$(field "$P1" payment_provider provider)=coinsnap" coinsnap_store_id=STORE1 coinsnap_api_key=TESTKEY_abcd1234)
P2=$(settings_form)
t "9.5c: both saves went through (HTTP $C1, $C2)" "$(yes_if test "$C1" = 302 -a "$C2" = 302)"
wpq option delete fake_api_down >/dev/null
t '9.5c: after a refused key and an unreachable server, the settings page holds no transport error text and no key' "$(yes_if sh -c '! printf "%s%s" "$0" "$1" | grep -q -i -e "cURL error" -e "e2e: outgoing" -e "WRONGKEY_9999" -e "TESTKEY_abcd1234" -e "http_request_failed"' "$P1" "$P2")"
configure coinsnap

echo "== 12.3: the connection check survives a payment-server call that throws"
HTML=$(settings_form); NONCE=$(ajax_nonce "$HTML")
D0=$(debug_size)
wpq option update e2e_http_throw 1 >/dev/null
R=$(curl -s -b "$ADMIN" -w '\nHTTP %{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_connection_handler -d apiNonce="$NONCE")
configure btcpay
R2=$(curl -s -b "$ADMIN" -w '\nHTTP %{http_code}' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_connection_handler -d apiNonce="$NONCE")
wpq option delete e2e_http_throw >/dev/null; configure coinsnap
t '12.3: Coinsnap and BTCPay: HTTP 200 and a JSON answer result=false, no fatal error' "$(yes_if sh -c 'for r in "$0" "$1"; do printf "%s" "$r" | grep -q "HTTP 200" && printf "%s" "$r" | grep -q "\"result\":false" || exit 1; done' "$R" "$R2")" "$R | $R2"
PB=$(php_problems_since "$D0" | grep 'PHP Fatal')
t '12.3: no PHP fatal error in the debug log' "$(yes_if test -z "$PB")" "$PB"

echo "== 9.5a: no Access-Control-Allow-Origin on the public actions and the post page"
J=$TMP/v1
H1=$(curl -si -c "$J" -b "$J" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_check_access -d postId="$POST")
H2=$(curl -si "$BASE/?p=$POST")
t '9.5a: no CORS header' "$(yes_if sh -c '! printf "%s%s" "$0" "$1" | grep -qi "access-control-allow-origin"' "$H1" "$H2")"

echo "== 9.3b: no payment for a password-protected, a draft or a private post"
PP=$(wpq post create --post_status=publish --post_password=secret --post_title='Locked by password' --post_content="T [paywall_payment id=\"$PW\"] $MARK" --porcelain)
PD=$(wpq post create --post_status=draft --post_title='Draft' --post_content="T [paywall_payment id=\"$PW\"] $MARK" --porcelain)
PV=$(wpq post create --post_status=private --post_title='Private' --post_content="T [paywall_payment id=\"$PW\"] $MARK" --porcelain)
N0=$(http_count)
A=$(start "$PP" "$TMP/v2"); B=$(start "$PD" "$TMP/v2"); C=$(start "$PV" "$TMP/v2")
t '9.3b: each start answers success=false' "$(yes_if sh -c 'for r in "$0" "$1" "$2"; do printf "%s" "$r" | grep -q "\"success\":false" || exit 1; done' "$A" "$B" "$C")" "$A $B $C"
NR=$(http_since "$N0" "$PROV")
t '9.3b: and no request reached a payment server' "$(yes_if test "$NR" = 0)"

echo "== Fix 5 (escaping): a paywall title with HTML is printed as text"
PX=$(wpq post create --user=1 --post_type=paywall-shortcode --post_status=publish --post_title='<script>alert(1)</script>Wall' --porcelain)
wpq post meta update "$PX" _coinsnap_paywall_price 1 >/dev/null; wpq post meta update "$PX" _coinsnap_paywall_currency EUR >/dev/null
PXP=$(wpq post create --post_status=publish --post_title='Escape' --post_content="T [paywall_payment id=\"$PX\"] $MARK" --porcelain)
H=$(curl -sL "$BASE/?p=$PXP")
t 'Fix 5: the title is escaped in the paywall box' "$(yes_if both hasnt "$H" '<script>alert' -- has "$H" '&lt;script&gt;alert')"

echo "== 9.6a / 6.1: serialized objects in the cookies run nothing and unlock nothing"
D0=$(debug_size)
SER='O%3A8%3A%22stdClass%22%3A1%3A%7Bs%3A10%3A%22invoice_id%22%3Bs%3A3%3A%22abc%22%3B%7D'
R=$(curl -s -b "coinsnap_initiated_$POST=$SER; coinsnap_paywall_token=$SER" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_check_access -d postId="$POST")
t '6.1: status check answers not paid' "$(yes_if has "$R" '"paid":false')" "$R"
NM=$(curl -sL -b "coinsnap_initiated_$POST=$SER; coinsnap_paywall_token=$SER" "$BASE/?p=$POST" | grep -c $MARK)
t '6.1: the post stays locked with those cookies' "$(yes_if test "$NM" = 0)"
PB=$(php_problems_since "$D0" | grep coinsnap-paywall)
t '6.1: no PHP error or warning from the plugin' "$(yes_if test -z "$PB")" "$PB"

echo "== 6.7 / 14.19: two invoices for one post, the earlier one paid: access"
V=$TMP/v3
I1=$(inv_of "$(start "$POST" "$V")"); sleep 1; I2=$(inv_of "$(start "$POST" "$V")")
settle coinsnap "$I1"
R=$(check "$POST" "$V")
RD=$(reads "$POST" "$V")
t "6.7: paying the first of two invoices ($I1, then $I2) unlocks the post" "$(yes_if both has "$R" '"paid":true' -- test "$RD" = 1)" "$R"

echo "== 9.6e / 6.9: payment records survive cleared caches and transients"
V=$TMP/v4
I=$(inv_of "$(start "$POST" "$V")")
wpq transient delete --all >/dev/null; wpq cache flush >/dev/null
settle coinsnap "$I"
R=$(check "$POST" "$V")
RD=$(reads "$POST" "$V")
t '6.9: after deleting every transient and flushing the cache between start and payment, the payment is accepted' "$(yes_if both has "$R" '"paid":true' -- test "$RD" = 1)" "$R"

echo "== 10.2 / 10.3 / 10.4: excerpts"
PE=$(wpq post create --post_status=publish --post_title='Hand excerpt' --post_excerpt='HANDWRITTENEXCERPT' --post_content="Teaser [paywall_payment id=\"$PW\"] $MARK" --porcelain)
PS=$(wpq post create --post_status=publish --post_title='Starts with wall' --post_content="[paywall_payment id=\"$PW\"] $MARK only paid words here." --porcelain)
X1=$(curl -s "$BASE/?rest_route=/wp/v2/posts/$PE" | jget '$j["excerpt"]["rendered"] ?? ""')
X2=$(curl -s "$BASE/?rest_route=/wp/v2/posts/$PS" | jget '$j["excerpt"]["rendered"] ?? ""')
t '10.2: a hand-written excerpt is left as written' "$(yes_if has "$X1" HANDWRITTENEXCERPT)" "$X1"
X2T=$(printf '%s' "$X2" | tr -d '[:space:]')
t '10.3: a post that starts with the paywall gets a non-empty excerpt without paid words' "$(yes_if both test -n "$X2T" -- hasnt "$X2" "$MARK")" "$X2"
X3=$(curl -s -b "$V" "$BASE/?rest_route=/wp/v2/posts/$POST" | jget '$j["excerpt"]["rendered"] ?? ""')
X4=$(curl -s "$BASE/?rest_route=/wp/v2/posts/$POST" | jget '$j["excerpt"]["rendered"] ?? ""')
t '10.4: the visitor who paid gets the normal excerpt (with the paid words); a visitor who did not, does not' "$(yes_if sh -c 'printf "%s" "$0" | grep -q '"$MARK"' && ! printf "%s" "$1" | grep -q '"$MARK"'' "$X3" "$X4")" "$X3 | $X4"

echo "== 14.10 / 12.5: a refused invoice: no PHP warning, the visitor sees the generic text, the log has status and reason"
D0=$(debug_size)
wpq option update e2e_refuse_invoice 1 >/dev/null
R=$(start "$POST" "$TMP/v5")
configure btcpay; RB=$(start "$POST" "$TMP/v5"); configure coinsnap
wpq option delete e2e_refuse_invoice >/dev/null
t '14.10: both providers: the visitor gets the generic message only' "$(yes_if sh -c 'for r in "$0" "$1"; do printf "%s" "$r" | grep -q "Payment could not be started" && ! printf "%s" "$r" | grep -q "minimum" || exit 1; done' "$R" "$RB")" "$R | $RB"
PB=$(php_problems_since "$D0")
t '14.10: no PHP warning or notice' "$(yes_if test -z "$PB")" "$PB"
LOG=$(plugin_log)
t '12.5: the log has the status and the reason of the refusal' "$(yes_if has "$LOG" 'invoice create failed status=400 message=Amount is below the minimum of this store.')"

echo "== core 1.1.0 'Fix' (old invoices): API unreachable keeps the 1.3.2 cookie, then the paid invoice unlocks"
OLDI="oldinv$(date +%s)"
wpq option update coinsnap_paywall_security_upgraded_at "$(date +%s)" >/dev/null
php_eval '$i = get_option("fake_invoices"); $i["'"$OLDI"'"] = array("id" => "'"$OLDI"'", "status" => "New", "amount" => 2500, "invoiceAmount" => 2.5, "fiatAmount" => 2.5, "currency" => "EUR", "metadata" => array("type" => "Coinsnap Bitcoin Paywall", "orderId" => "CS-1"), "checkoutLink" => "x"); update_option("fake_invoices", $i);'
wpq option update fake_api_down 1 >/dev/null
CK="coinsnap_initiated_$POST=%7B%22invoice_id%22%3A%22$OLDI%22%2C%22post_id%22%3A$POST%7D"
R=$(curl -s -D "$TMP/h" -b "$CK" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_check_access -d postId="$POST")
t 'API down: status check answers pending, and the old cookie is not deleted' "$(yes_if sh -c 'printf "%s" "$0" | grep -q "\"pending\":true" && ! grep -qi "set-cookie: coinsnap_initiated_" "$1"' "$R" "$TMP/h")" "$R"
wpq option delete fake_api_down >/dev/null
settle coinsnap $OLDI
V=$TMP/v6
R=$(curl -s -c "$V" -b "$CK" "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_check_access -d postId="$POST")
RD=$(reads "$POST" "$V")
t 'API back, invoice settled: access for that visitor' "$(yes_if both has "$R" '"paid":true' -- test "$RD" = 1)" "$R"

echo "== webhooks (6.3, Fix 5, core 1.1.0/1.2.0 webhook rows): no unsigned, forged or stale webhook changes anything"
V=$TMP/v7; I=$(inv_of "$(start "$POST" "$V")"); settle coinsnap "$I"
ROWQ="SELECT status FROM $(wpq db prefix)coinsnap_paywall_invoices WHERE invoice_id='$I'"
BODY='{"type":"Settled","invoiceId":"'"$I"'","metadata":{"orderId":"x"}}'
TS=$(date +%s); SIG=$(printf '%s.%s' "$TS" "$BODY" | openssl dgst -sha256 -hmac 'guessed-secret' | awk '{print $NF}')
OLD=$(( TS - 600 )); SIGOLD=$(printf '%s.%s' "$OLD" "$BODY" | openssl dgst -sha256 -hmac 'guessed-secret' | awk '{print $NF}')
BSIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac 'guessed-secret' | awk '{print $NF}')
CODES=""
for u in "$BASE/?rest_route=/coinsnap-paywall/v1/webhook/coinsnap" "$BASE/wp-json/coinsnap-paywall/v1/webhook/coinsnap"; do
  CODES="$CODES $(curl -s -o /dev/null -w '%{http_code}' -X POST "$u" -H 'Content-Type: application/json' --data-binary "$BODY")"
  CODES="$CODES $(curl -s -o /dev/null -w '%{http_code}' -X POST "$u" -H 'Content-Type: application/json' -H "X-Coinsnap-Signature: t=$TS,v1=$SIG" --data-binary "$BODY")"
  CODES="$CODES $(curl -s -o /dev/null -w '%{http_code}' -X POST "$u" -H 'Content-Type: application/json' -H "X-Coinsnap-Signature: t=$OLD,v1=$SIGOLD" --data-binary "$BODY")"
done
CODES="$CODES $(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/?rest_route=/coinsnap-paywall/v1/webhook/btcpay" -H 'Content-Type: application/json' -H "BTCPay-Sig: sha256=$BSIG" --data-binary "$BODY")"
echo "INFO webhook answers: $CODES"
t 'webhooks: unsigned, wrongly signed and stale webhooks all get a non-2xx answer' "$(yes_if all_non2xx "$CODES")"
ST=$(wpq db query "$ROWQ" --skip-column-names | tr -d '\r')
t 'webhooks: the invoice row is still pending after them' "$(yes_if test "$ST" = pending)"
wpq option patch insert coinsnap_paywall_options disable_webhook_verification 1 >/dev/null 2>&1 || wpq option patch update coinsnap_paywall_options disable_webhook_verification 1 >/dev/null
C=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/?rest_route=/coinsnap-paywall/v1/webhook/coinsnap" -H 'Content-Type: application/json' --data-binary "$BODY")
ST=$(wpq db query "$ROWQ" --skip-column-names | tr -d '\r')
t "core 1.1.0 'Disable Webhook Verification': a saved switch does not let an unsigned webhook through ($C), row pending" "$(yes_if both all_non2xx "$C" -- test "$ST" = pending)"
configure coinsnap

echo "== 6.3: a forged Host header does not change where webhooks go"
N0=$(http_count)
curl -s -o /dev/null -H 'Host: evil.example' "$BASE/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_create_invoice -d postId="$POST"
curl -s -o /dev/null -H 'Host: evil.example' -b "$ADMIN" "$BASE/wp-admin/$(page_slug)"
curl -s -o /dev/null -H 'Host: evil.example' -b "$ADMIN" "$BASE/wp-admin/"
REC=$(wpq option get coinsnap_paywall_webhook --format=json)
NE=$(http_since "$N0" 'false !== strpos($r[4], "evil.example")')
t '6.3: no webhook was registered or moved to the forged host, and the saved webhook URL does not name it' "$(yes_if both test "$NE" = 0 -- hasnt "$REC" evil.example)"

echo "== core 1.2.0 check_webhook (6.15): 401, 403, 429, 5xx or another 400 on the webhook list registers nothing"
for code in 401 403 429 500 400; do
  wpq option update e2e_webhook_list $code >/dev/null
  wpq option delete coinsnap_paywall_webhook >/dev/null; wpq transient delete coinsnap_paywall_webhook_backoff >/dev/null
  N0=$(http_count)
  PG=$(settings_form)
  L=$(printf '%s' "$PG" | grep -o 'admin-post.php?action=coinsnap_paywall_register_webhook[^"]*' | head -1 | sed 's/&#038;/\&/g; s/&amp;/\&/g')
  if [ -n "$L" ]; then curl -s -o /dev/null -b "$ADMIN" "$BASE/wp-admin/$L"; else curl -s -o /dev/null -b "$ADMIN" "$BASE/wp-admin/admin-post.php?action=coinsnap_paywall_register_webhook"; fi
  NW=$(http_since "$N0" '$r[0] !== "GET" && false !== strpos($r[2], "/webhooks")'); SEC=$(wpq option get coinsnap_paywall_webhook --format=json | jget '$j["coinsnap"]["secret"] ?? ""')
  t "6.15: webhook list answers $code: no webhook created, none deleted, no secret saved" "$(yes_if both test "$NW" = 0 -- test -z "$SEC")"
done
wpq option delete e2e_webhook_list >/dev/null; wpq transient delete coinsnap_paywall_webhook_backoff >/dev/null

echo "== core 1.1.0 'Logs page' / 'Log files': only administrators read the log, and it is not public"
for pg in coinsnap_paywall-logs coinsnap_paywall-transactions; do
  H=$(curl -s -b "$SUB" "$BASE/wp-admin/admin.php?page=$pg")
  t "core 1.1.0: a subscriber gets no $pg page" "$(yes_if sh -c '! printf "%s" "$0" | grep -q -e "Plugin Logs" -e "csc-logs" -e "<h1>Transactions"' "$H")"
done
C1=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/wp-content/uploads/paywall-logs/paywall.log")
C2=$(curl -s "$BASE/wp-content/uploads/paywall-logs/" | grep -c '\.log')
t "core 1.1.0: no log file under its plain name ($C1) and no listing of the log folder" "$(yes_if test "$C1" != 200 -a "$C2" = 0)"

echo "== 9.5d / 6.13 / 9.6g: SECURITY lines at most 10 a minute; no key and no store ID in the log"
S=$(date +%S); S=${S#0}; if [ "$S" -gt 25 ]; then sleep $((62 - S)); fi
V=$TMP/v8; IDS=""
for n in 1 2 3 4 5 6 7 8 9 10 11 12; do IDS="$IDS $(inv_of "$(start "$POST" "$V")")"; done
for i in $IDS; do settle coinsnap "$i" '$x["metadata"]["postId"] = "999999";'; done
L0=$(plugin_log | grep -c 'not ours')
for n in 1 2 3 4; do check "$POST" "$V" >/dev/null; done
LOG=$(plugin_log)
L1=$(printf '%s\n' "$LOG" | grep -c 'not ours'); M=$(printf '%s\n' "$LOG" | grep -c 'more rejections this minute')
echo "INFO 'not ours' lines before $L0, after $L1; 'more rejections' lines $M"
D=$((L1 - L0))
t '9.5d: 12 rejections in one minute give at most 10 SECURITY lines and one "more rejections" line' "$(yes_if test "$D" -le 10 -a "$D" -ge 1 -a "$M" -ge 1)"
t '6.13 / 9.6g: the log holds no API key and no store ID' "$(yes_if sh -c '! printf "%s" "$0" | grep -q -e TESTKEY_abcd1234 -e BTCKEY_fake5678 -e STORE1' "$LOG")"

echo
echo "$PASS passed, $FAIL failed"
exit $(( FAIL > 0 ? 1 : 0 ))
