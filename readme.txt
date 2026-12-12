=== PayAgents for WooCommerce ===
Contributors: uniquedutifullyc47bd43ca5
Tags: woocommerce, ai, llms-txt, lightning, usdc
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let AI assistants find your products accurately, and let AI agents buy them, paid in Bitcoin (Lightning) or USDC.

== Description ==

Shoppers increasingly ask AI assistants such as ChatGPT, Claude and Perplexity to find products for them. Most WooCommerce stores are hard for these assistants to read: options, sizes, stock and prices are hidden behind scripts and page layouts.

PayAgents for WooCommerce publishes your catalog in a form AI assistants understand, and lets AI agents that carry their own wallet order from you directly.

**Get found by AI assistants (free, no account needed for the data)**

* `/llms.txt`: a plain-text guide to your store, its products and how to order.
* A JSON catalog API with search in the shopper's own words ("black leather shoe, size 9, wide"), filters for options, price and stock, and every variation with its own price and stock.
* Product structured data (schema.org) with each option and its price, added to WooCommerce's own markup (also works with Yoast SEO and Rank Math).
* Pointers that assistants follow: a `<link>` tag, an HTTP `Link` header and `robots.txt` rules for AI user agents.
* Optional: a single line in your footer telling shoppers their AI assistant can order here. Nothing is shown on your storefront until you choose it.

**Sell to AI agents**

* Physical products: an agent sends one order request and receives an HTTP 402 payment request with your real total, including your shipping and tax rules. It pays and repeats the request, and a normal WooCommerce order is created.
* Digital products (virtual or downloadable): an agent requests the item, pays, and receives the download link or licence details in the same response.
* Payments use open protocols: x402 (USDC on Base) and L402 (Bitcoin over the Lightning Network). Any compatible agent wallet can pay; buyers do not need a PayAgents account.
* Orders look like any other WooCommerce order. Shoppers see the payment method as "AI assistant checkout"; protocol details stay in admin-only order notes.
* Stock is held while a payment request is open and released if it expires.

**Good to know**

* Mainstream consumer AI assistants are excellent at finding and comparing products, but may decline to pay in cryptocurrency on a shopper's behalf. Payments come from AI agents whose owners give them a wallet and budget, and from crypto-native shoppers.
* Crypto payments are final. See the FAQ for refunds.
* Simple and variable products are supported. Grouped, external and subscription products are not offered to agents.

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. Go to **WooCommerce → PayAgents**.
3. Enter your PayAgents API key, choose how you want to be paid (see FAQ) and choose whether to show the footer line for AI assistants.
4. Click **Save & Connect Store to PayAgents**. Nothing is sent to PayAgents before this step.
5. Open the **Readiness Check** tab and fix anything it flags (for example, permalinks or a host that strips the `Authorization` header).

== External services ==

This plugin relies on the PayAgents service (https://payagents.io), operated by PayAgents, to create payment requests and confirm payments. The plugin contacts it only after an administrator connects the store, and only for the actions below. Requests go to `https://api.payagents.io` (or the API URL set in the plugin settings).

* **Connecting the store** (`POST /v1/stores/connect`), when an administrator clicks "Save & Connect Store to PayAgents": your site URL, store currency, chosen settlement mode and, if you chose one, your Lightning or Base USDC payout address, plus the plugin version.
* **Creating a payment request** (`POST /v1/charge/challenge`), when an AI agent orders without paying yet: store ID, order ID (or a random reference for digital purchases), order total in minor units, currency, hold time, a one-way hash used to detect duplicate requests, and the endpoint path and HTTP method.
* **Confirming a payment** (`POST /v1/charge/verify`), when an agent repeats the request with a payment proof: store ID, the charge ID when known, the payment proof headers (`Payment-Signature`, `X-Payment` or `Authorization: L402`), and the endpoint path and HTTP method.

PayAgents sends signed webhooks back to your store (`/wp-json/payagents/v1/webhook`) when a payment is confirmed or a payment request expires.

The buyer's name, email, address and phone number stay in WooCommerce; they are not sent to PayAgents. To settle payments, PayAgents uses payment providers on its side (an x402 facilitator for USDC on Base and a Lightning provider for Bitcoin). The plugin never contacts those providers directly.

* Terms of Service: https://payagents.io/terms.html
* Privacy Policy: https://payagents.io/privacy.html

The catalog, `/llms.txt` and structured data are generated by your own site and do not contact any external service.

== Frequently Asked Questions ==

= Do my regular customers see anything about crypto? =

No. Human checkout is unchanged and the PayAgents payment method is hidden from it. The optional footer line only says that a shopper's AI assistant can browse and order from your store.

= How do I get paid? =

Choose a settlement mode when connecting:

* **Managed**: payments are credited to your PayAgents balance.
* **Lightning address**: Lightning payments go straight to your own Lightning address.
* **Base USDC address**: USDC payments go straight to your own wallet on Base.

= How do refunds work? =

Payments made by AI agents are final; there is no chargeback. To refund:

1. Send the amount back to the buyer: from your own wallet for Lightning or USDC address settlement, or by contacting PayAgents support for managed settlement. Ask the buyer for a refund address or Lightning invoice through the order email.
2. In WooCommerce, open the order and use **Refund → Refund manually** so stock and reports are updated.

= Which products can AI agents buy? =

Published simple and variable products that are in stock and have a price. You can limit this to selected categories or exclude products in the settings. Digital (virtual or downloadable) products are delivered instantly in the paid response.

= Does this slow down my store? =

No. Nothing is added to normal page loads except a small link tag, HTTP header and structured data. The catalog and `/llms.txt` are only built when an assistant requests them, and calls to PayAgents only happen when an agent places an order.

= L402 (Lightning) retries keep returning HTTP 402 on Apache, CGI or shared hosting =

Some hosts strip the `Authorization` header before PHP receives it. Add this line to your site's `.htaccess` rewrite block (WordPress already reads `REDIRECT_HTTP_AUTHORIZATION`):

`RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]`

Then re-run **WooCommerce → PayAgents → Readiness Check** and confirm **L402 Authorization Header Passthrough** passes.

= My store is behind Cloudflare or another proxy =

Cloudflare is detected automatically for rate limiting. For other reverse proxies, use the `payagents_trusted_proxy_ranges` or `payagents_client_ip` filters.

== Changelog ==

= 1.0.1 =
* Tested with WordPress 7.2 and WooCommerce 11.3.
* Declares WooCommerce as a required plugin.
* Updated links to the source code, Terms of Service and Privacy Policy.

= 1.0.0 =
* AI discovery: `/llms.txt`, a JSON catalog with search in shoppers' words, option/price/stock filters and every variation, per-option schema.org data (WooCommerce, Yoast SEO, Rank Math), link tag, HTTP Link header and robots.txt rules.
* HTTP 402 checkout for AI agents (x402 USDC on Base, L402 Lightning) with the store's own shipping and tax, stock holds and expiry.
* Instant delivery of digital products in the paid response.
* Optional footer line for AI assistants (off until the merchant chooses it).
* Signed webhooks with replay protection, per-order locking, and Cloudflare-aware rate limiting.
* Readiness checks for permalinks, caching and Authorization header passthrough.
* HPOS compatible.

== Upgrade Notice ==

= 1.0.1 =
Compatibility and documentation update. No changes to how the plugin works.

= 1.0.0 =
First public release.
