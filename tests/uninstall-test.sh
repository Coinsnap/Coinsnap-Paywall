#!/bin/bash
# Uninstall removes only this plugin's data (ledger 9.6i), through WordPress's own uninstall (wp plugin uninstall).
# 1.3.3: its two tables and four options, nothing of another plugin. On coinsnap-core also: core's payment table of
# this plugin, its amount records and index, the webhook record, its transients and its log folder.
#
# THROWAWAY TEST SITES ONLY: it uninstalls the plugin (its files are kept: --skip-delete) and activates it again.
#   COINSNAP_PAYWALL_TEST_SITE=1 WP=/path/to/wp-cli-wrapper /bin/bash tests/uninstall-test.sh
# Works on 1.3.3 and on the version built on coinsnap-core; the checks of what only the latter creates (core's
# payment table, amount records, webhook record, log folder) run when it is installed. bash 3.2-safe.
[ "${COINSNAP_PAYWALL_TEST_SITE:-}" = "1" ] || { echo "FAIL refused: set COINSNAP_PAYWALL_TEST_SITE=1 (throwaway test sites only)"; echo "0 passed, 1 failed"; exit 1; }
WP=${WP:?WP=wp-cli wrapper}
PASS=0; FAIL=0
t() { if [ "$2" = "0" ]; then echo "PASS $1"; PASS=$((PASS + 1)); else echo "FAIL $1${3:+ -- $3}"; FAIL=$((FAIL + 1)); fi; }
yes_if() { if "$@"; then echo 0; else echo 1; fi; }
wpq() { "$WP" "$@" 2>/dev/null; }

NEWCORE=$(wpq eval 'echo function_exists("coinsnap_paywall_core") ? 1 : 0;')
PFX=$(wpq db prefix)
echo "INFO plugin on coinsnap-core: $NEWCORE, table prefix $PFX"
# This plugin's data, as a running site has it.
wpq eval 'Coinsnap_Paywall_Security::install(); update_option("coinsnap_paywall_options", array("coinsnap_store_id" => "S", "coinsnap_api_key" => "uninstall-key")); update_option("coinsnap_paywall_connection_result", array("success" => true, "message" => "x")); global $wpdb; $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}coinsnap_paywall_access (id INT AUTO_INCREMENT PRIMARY KEY)"); $wpdb->replace(Coinsnap_Paywall_Security::table(), array("invoice_id" => "uninst1", "paywall_id" => 1, "post_id" => 2, "token_hash" => str_repeat("a", 64), "provider" => "coinsnap", "amount" => "1.00", "currency" => "EUR", "duration_hours" => 1, "status" => "pending", "created_at" => gmdate("Y-m-d H:i:s"))); set_transient("coinsnap_paywall_seclog_" . gmdate("YmdHi"), 1, 120);' >/dev/null
if [ "$NEWCORE" = 1 ]; then
  wpq eval 'update_option("coinsnap_paywall_webhook", array("coinsnap" => array("id" => "1", "secret" => "s"))); CoinsnapCore\Database\PaymentTable::activate(coinsnap_paywall_core()); CoinsnapCore\Webhook\InvoiceCheck::record(coinsnap_paywall_core(), "uninst1", "1.00", "EUR"); coinsnap_paywall_logger()->error("uninstall test line");' >/dev/null
fi
# Another plugin's data on the same site, including core's records of another Coinsnap plugin and the shared ones.
wpq eval 'update_option("coinsnap_bitcoin_donation_options", array("k" => "v")); update_option("coinsnap_bitcoin_donation_webhook", array("coinsnap" => array("secret" => "other"))); update_option("coinsnap_core_inv_" . md5("coinsnap_bitcoin_donation_options|uninst1"), array("amount" => "1", "currency" => "EUR")); update_option("coinsnap_core_records_since", time() - 10); global $wpdb; $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}coinsnap_donation_payments (id INT AUTO_INCREMENT PRIMARY KEY)"); set_transient("coinsnap_donation_keep", 1, 600); wp_mkdir_p(wp_upload_dir(null, false)["basedir"] . "/donation-logs");' >/dev/null
OWN_REC=$(wpq eval 'echo "coinsnap_core_inv_" . md5("coinsnap_paywall_options|uninst1");')

wpq plugin deactivate coinsnap-paywall >/dev/null
OUT=$("$WP" plugin uninstall coinsnap-paywall --skip-delete 2>&1); echo "wp plugin uninstall: $OUT"

tables() { wpq db query "SHOW TABLES LIKE '${PFX}coinsnap%'" --skip-column-names | tr -d '\r' | tr '\n' ' '; }
opt_exists() { wpq option get "$1" >/dev/null 2>&1 && echo yes || echo no; }
T=$(tables); echo "INFO tables left: $T"
t "the plugin's tables are gone (invoices, the 1.3.2 access table)" "$(yes_if test -z "$(printf '%s' "$T" | grep -o "${PFX}coinsnap_paywall_[a-z]*")")" "$T"
LEFT=""
for o in coinsnap_paywall_options coinsnap_paywall_connection_result coinsnap_paywall_db_version coinsnap_paywall_security_upgraded_at coinsnap_paywall_webhook; do
  [ "$(opt_exists $o)" = yes ] && LEFT="$LEFT $o"
done
t "the plugin's options are gone (settings with keys, connection result, versions, webhook record)" "$(yes_if test -z "$LEFT")" "$LEFT"
if [ "$NEWCORE" = 1 ]; then TR=$(wpq db query "SELECT COUNT(*) FROM ${PFX}options WHERE option_name LIKE '\\_transient\\_coinsnap\\_paywall\\_%'" --skip-column-names | tr -d '\r')
t "the plugin's transients are gone" "$(yes_if test "$TR" = 0)" "$TR left"; fi
DON=$(opt_exists coinsnap_bitcoin_donation_options); DWH=$(opt_exists coinsnap_bitcoin_donation_webhook); DREC=$(opt_exists "coinsnap_core_inv_$(wpq eval 'echo md5("coinsnap_bitcoin_donation_options|uninst1");')"); SINCE=$(opt_exists coinsnap_core_records_since)
DT=$(printf '%s' "$T" | grep -c "${PFX}coinsnap_donation_payments"); DTR=$(wpq transient get coinsnap_donation_keep)
t "another plugin's options, webhook record, amount record, table and transient stay; core's shared option stays" "$(yes_if test "$DON$DWH$DREC$SINCE" = yesyesyesyes -a "$DT" = 1 -a "$DTR" = 1)" "$DON $DWH $DREC $SINCE table:$DT transient:$DTR"
if [ "$NEWCORE" = 1 ]; then
  t "core's amount record of this plugin's invoice is gone" "$(yes_if test "$(opt_exists "$OWN_REC")" = no)"
  t "core's index of this plugin's records is gone" "$(yes_if test "$(opt_exists "coinsnap_core_inv_index_$(wpq eval 'echo md5("coinsnap_paywall_options");')")" = no)"
  LOGDIR=$(wpq eval 'echo is_dir(wp_upload_dir(null, false)["basedir"] . "/paywall-logs") ? "yes" : "no";'); DLOG=$(wpq eval 'echo is_dir(wp_upload_dir(null, false)["basedir"] . "/donation-logs") ? "yes" : "no";')
  t "the plugin's log folder is gone, another plugin's stays" "$(yes_if test "$LOGDIR" = no -a "$DLOG" = yes)" "paywall-logs: $LOGDIR, donation-logs: $DLOG"
fi
PW=$(wpq post list --post_type=paywall-shortcode --format=count)
echo "INFO paywalls (content) left: $PW"

# Leave the site as it was: the other plugin's test data removed, the plugin active again.
wpq eval 'delete_option("coinsnap_bitcoin_donation_options"); delete_option("coinsnap_bitcoin_donation_webhook"); delete_option("coinsnap_core_inv_" . md5("coinsnap_bitcoin_donation_options|uninst1")); delete_transient("coinsnap_donation_keep"); global $wpdb; $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}coinsnap_donation_payments"); @rmdir(wp_upload_dir(null, false)["basedir"] . "/donation-logs");' >/dev/null
wpq plugin activate coinsnap-paywall >/dev/null
wpq eval 'coinsnap_paywall_maybe_upgrade();' >/dev/null
echo
echo "$PASS passed, $FAIL failed"
exit $(( FAIL > 0 ? 1 : 0 ))
