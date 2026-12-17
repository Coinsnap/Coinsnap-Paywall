=== Coinsnap Paywall ===
Contributors: coinsnap
Tags: bitcoin, lightning, paywall, micropayments, btcpay
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.3.5
License: GPL2
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Monetize WordPress content with a Bitcoin paywall. Lock articles, videos, files or sections and unlock them with Lightning or on-chain payments.

== Description ==

= Bitcoin paywall for WordPress =

Coinsnap Paywall turns your WordPress site into a simple **pay-per-access** platform.

Protect premium articles, reports, videos, audio, downloads, files or individual content sections and let visitors unlock them with a one-time Bitcoin payment.

Visitors do not need a subscription or user account. Payments can be made with **Bitcoin via Lightning or on-chain** using Coinsnap or your own BTCPay Server.

Coinsnap is **Bitcoin payment software for merchants** and a brand of **Onlineshop24 d.o.o., Serbia**.

= Key features =

* Monetize WordPress content with a **one-time Bitcoin payment**
* Support for **Lightning and Bitcoin on-chain**
* Protect articles, reports, videos, audio, files, downloads and content sections
* Create multiple individual paywalls
* Set a custom **price and currency**
* Define how many hours content remains unlocked
* Custom paywall description and payment-button text
* Light and dark themes
* Shortcode-based placement
* Instant access after successful payment
* No visitor registration or subscription required
* Support for **Coinsnap** and **BTCPay Server**
* Multiple supported Coinsnap currencies
* Visual Composer support
* Non-custodial / self-custody payment model
* Optional bank settlement through supported Coinsnap partners

= Typical use cases =

Use the plugin for:

* premium articles and reports
* research and analysis
* pay-per-view videos
* bonus podcast or audio content
* tutorials and guides
* downloadable files
* templates and digital resources
* exclusive content sections

= How it works =

1. Install and activate Coinsnap Paywall.
2. Connect Coinsnap or your own BTCPay Server.
3. Create a paywall under **Paywall Shortcodes**.
4. Set the description, button text, price and currency.
5. Define how long access remains unlocked.
6. Choose a light or dark theme.
7. Copy the generated shortcode into a WordPress post or page.
8. Place the premium content behind the paywall.
9. A visitor pays with Bitcoin and receives access after successful payment.

= Paywall settings =

Each paywall can be configured independently with:

* Description
* Payment button text
* Price
* Currency
* Access duration in hours
* Light or dark theme

= Shortcode =

Each paywall uses a shortcode in this format:

[paywall_payment id="123"]

Replace 123 with the ID of the paywall generated in WordPress.

= Coinsnap or BTCPay Server =

The plugin supports two payment-provider modes:

* **Coinsnap** — accept Bitcoin and Lightning without operating your own Bitcoin payment infrastructure.
* **BTCPay Server** — connect your own self-hosted BTCPay Server.

All paywalls use the payment provider selected in the plugin settings.

= Access duration =

You can define how many hours purchased content remains unlocked after payment.

= Settlement =

With Coinsnap, payments can be settled to a compatible Bitcoin or Lightning wallet.

One option is the [Coinsnap Wallet](https://coinsnap.io/wallet/).

Coinsnap follows a non-custodial / self-custody approach and does not hold merchant Bitcoin.

Depending on the merchant setup and supported partner integrations, Bitcoin payments can also be converted and settled to a bank account.

= More information =

* Product page: https://coinsnap.io/wp-plugins/wp-bitcoin-paywall/
* User Guide: https://coinsnap.io/user-guides/wp-bitcoin-paywall-user-guide/
* WordPress Plugin Directory: https://wordpress.org/plugins/coinsnap-paywall/
* Demo: https://btcpaywall.com/
* GitHub: https://github.com/Coinsnap/Coinsnap-Paywall
* Coinsnap Wallet: https://coinsnap.io/wallet/
* Coinsnap API: https://docs.coinsnap.io/
* Coinsnap account: https://app.coinsnap.io/register

== Installation ==

1. In WordPress, go to **Plugins → Add New**.
2. Search for **Coinsnap Paywall**.
3. Click **Install Now** and activate the plugin.
4. Go to **Coinsnap Paywall → Settings**.
5. Select Coinsnap or BTCPay Server and connect the provider.
6. Open **Paywall Shortcodes** and create a paywall.
7. Configure price, currency, duration and theme.
8. Copy the generated shortcode to a post or page.
9. Make a test payment.

== Frequently Asked Questions ==

= What does the Coinsnap Paywall do? =

It locks WordPress content and unlocks it after a successful one-time Bitcoin or Lightning payment.

= What types of content can I protect? =

You can protect articles, pages, videos, audio, files, downloads and individual content sections.

= Can visitors pay with both Lightning and Bitcoin on-chain? =

Yes. The plugin supports both Lightning and Bitcoin on-chain payments.

= Do visitors need an account or subscription? =

No. The pay-per-access flow does not require visitor registration or a subscription.

= Can I create multiple paywalls? =

Yes. You can create multiple paywall configurations with different prices, currencies, durations and themes.

= Can I use my own BTCPay Server? =

Yes. BTCPay Server is supported as an alternative to Coinsnap.

= How long does content remain unlocked? =

You configure the access duration for each paywall in hours.

= Do I need my own Lightning node? =

No. When using Coinsnap, no own Lightning node or Bitcoin payment server is required.

= Does Coinsnap hold my Bitcoin? =

No. Coinsnap follows a non-custodial / self-custody approach and does not hold merchant Bitcoin.

= Can I receive settlement in euros? =

Depending on the merchant setup and supported partner integrations, Bitcoin payments can be converted and settled to a bank account.

== Screenshots ==

1. Install Coinsnap Paywall from the WordPress Plugin Directory
2. Coinsnap payment-provider settings
3. BTCPay Server payment-provider settings
4. Paywall Shortcodes list
5. Create a new paywall
6. Configure price, currency, access duration and theme
7. Add the paywall shortcode to WordPress content
8. Paywall displayed on the website
9. Bitcoin and Lightning payment page
10. Premium content unlocked after payment

== Changelog ==

= 1.0.0 :: 2024-07-08 =
* Initial release.

= 1.1.0 :: 2025-01-23 =
* Update: Gateway connection check is added

= 1.2.0 :: 2025-07-14 =
* Update: BTCPay and Coinsnap connection check is added on gateway change
* Update: Added metadata field called type in the transaction
* Update: Added support for Visual composer
* Update: Added Coinsnap currencies support
* Compatibility with Wordpress 6.8.1 is tested

= 1.3.0 :: 2025-12-02 =
* Update: Minimum order amount is added to connection status notice in backend.
* Update: Plugin is renamed to "Coinsnap Bitcoin Paywall"

= 1.3.1 :: 2025-12-03 =
* Plugin menu update
* Compatibility with Wordpress 6.9 is tested.

= 1.3.2 :: 2026-09-23 =
* Fix: Paid access was stored with a numeric session ID, so one payment could unlock the content for other visitors. Existing access records are reset on update.
* Security: Access is only granted after the payment is verified with the payment gateway.
* Security: Price, currency and access duration are taken from the paywall settings instead of the browser.
* Fix: BTCPay Server setup called a function that did not exist when the new API key came back from BTCPay Server.
* Fix: Connection status messages said "Coinsnap Bitcoin Voting" instead of "Coinsnap Bitcoin Paywall".
* Update: On a multisite, the plugin can be activated per site.
* Note: 1.3.2 was available on WordPress.org as a download only and was not offered as an update. 1.3.3 contains all of it.

= 1.3.3 :: 2026-12-01 =
* Security: Paid content is unlocked only after Coinsnap or BTCPay Server confirms that an invoice created by this plugin is paid in full. Amount and currency are now checked as well, and each invoice unlocks once.
* Security: Paid access belongs to the browser that paid, through a random access cookie instead of a PHP session. Access bought with earlier versions is not carried over; a payment started before the update is still accepted for 24 hours.
* Security: The two public requests that earlier versions used to check an invoice and grant access were removed. The page now only asks the site whether access has been paid.
* Security: API keys are no longer sent to the browser and are shown masked in the settings (leave the field empty to keep the saved key). The BTCPay Server setup accepts only a key limited to one store and asks for fewer permissions.
* Fix: Paid content no longer appears in automatic excerpts (REST API, RSS feed, embeds, archive and search pages). Visitors who paid and hand-written excerpts are not affected.
* Fix: With Coinsnap, the connection status no longer needs the CoinGecko exchange-rate service. Before, it said "No payment method is configured" or failed with an error when that service was unreachable.
* Update: When a connection fails, the connection status shows the payment server's reason (for example "HTTP 401: Unauthorized"). A refused invoice is written to the log with the reason.
* Update: Invoices carry an order ID and details of the purchase (post title, paywall, access duration), so payments are easier to match in Coinsnap or BTCPay Server.
* Compatibility with WordPress 7.1 is tested.

= 1.3.4 :: 2026-12-17 =
* Fix: Version 1.3.3 was published on WordPress.org without one of its files (includes/class-coinsnap-paywall-security.php), so the plugin stopped with a fatal error after the update. The file is included again. No other changes.

= 1.3.5 :: 2026-12-17 =
* Update: The plugin is now called "Coinsnap Paywall" and has a new icon in the WordPress menu. All Coinsnap plugins are listed together in the menu.
* Update: Payments, settings and the webhook now run on the shared Coinsnap payment library that all Coinsnap plugins use.
* Fix: Issues reported by the WordPress Plugin Check are resolved.
