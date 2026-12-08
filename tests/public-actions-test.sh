#!/bin/bash
# No public request can unlock a paywalled post or read plugin settings.
# Usage: tests/public-actions-test.sh <site-url> <post-id> <marker>
#   <post-id> is a published post whose content is "teaser [paywall_payment id=N] <marker>",
#   <marker> is a word that appears only after the shortcode. Run as a visitor who has not paid.
B=${1:?site url}; POST=${2:?post id}; MARK=${3:?marker}; F=0
check(){ if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1 (got: $2)"; F=$((F+1)); fi; }
ajax(){ curl -s -o /dev/null -w '%{http_code}' "$B/wp-admin/admin-ajax.php" "$@"; }
locked(){ curl -sL "$B/?p=$POST" | grep -c "$MARK"; }

# The two actions earlier versions used to grant access (1.3.1: to anyone; 1.3.2: after a status check) are gone.
check "coinsnap_paywall_grant_access is not an action" "$(ajax -d action=coinsnap_paywall_grant_access -d post_id="$POST" -d duration=99999)" 400
check "check_invoice_status is not an action" "$(ajax -d action=check_invoice_status -d invoice_id=anything)" 400
check "post still locked after both" "$(locked)" 0
# The status check never grants anything on the browser's word.
BODY=$(curl -s "$B/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_check_access -d postId="$POST" -d paid=1 -d status=Settled -d invoice_id=anything)
check "status check answers not paid" "$(echo "$BODY" | grep -c '"paid":false')" 1
check "status check returns paid and pending only" "$(echo "$BODY" | tr -d ' ')" '{"success":true,"data":{"paid":false,"pending":false}}'
# Forged cookies of the old versions and a made-up token.
curl -s -o /dev/null -b "PHPSESSID=0; coinsnap_paywall_token=$(printf 'a%.0s' $(seq 64)); coinsnap_initiated_$POST=%7B%22invoice_id%22%3A%22anything%22%2C%22post_id%22%3A$POST%7D" "$B/wp-admin/admin-ajax.php" -d action=coinsnap_paywall_check_access -d postId="$POST"
check "forged cookies unlock nothing" "$(curl -sL -b "PHPSESSID=0; coinsnap_paywall_token=$(printf 'a%.0s' $(seq 64))" "$B/?p=$POST" | grep -c "$MARK")" 0
# Admin-only actions and settings are closed to visitors.
check "connection check is admin only" "$(ajax -d action=coinsnap_paywall_connection_handler)" 400
check "BTCPay URL handler is admin only" "$(ajax -d action=coinsnap_paywall_btcpay_apiurl_handler -d host=https://example.org)" 400
check "REST settings need a login" "$(curl -s -o /dev/null -w '%{http_code}' "$B/?rest_route=/wp/v2/settings")" 401
# Since the move to coinsnap-core the plugin has REST routes: its two signed webhooks, nothing else.
ROUTES=$(curl -s "$B/?rest_route=/" | sed 's#\\/#/#g' | grep -o '"/coinsnap[^"]*"' | sort -u | tr '\n' ' ')
check "the plugin's only REST routes are its two webhooks" "$ROUTES" '"/coinsnap-paywall/v1" "/coinsnap-paywall/v1/webhook/btcpay" "/coinsnap-paywall/v1/webhook/coinsnap" '
check "an unsigned webhook is refused" "$(curl -s -o /dev/null -w '%{http_code}' "$B/?rest_route=/coinsnap-paywall/v1/webhook/coinsnap" -H 'Content-Type: application/json' -d '{"type":"Settled","invoiceId":"anything"}')" 401
check "BTCPay callback without state saves nothing and redirects" "$(curl -s -o /dev/null -w '%{http_code}' "$B/?paywall-btcpay-settings-callback=1" -d apiKey=made-up -d 'permissions[]=unrestricted')" 302
check "post still locked at the end" "$(locked)" 0
echo "$F failed"; exit $F
