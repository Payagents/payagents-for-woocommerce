# PayAgents for WooCommerce

Turn any WooCommerce store into an AI-agent-ready storefront with free LLM discovery and single-round-trip HTTP 402 (`x402` + `L402`) autonomous checkout.

---

## Setup

1. Copy the `payagents-for-woocommerce` directory into `wp-content/plugins/` (or zip and upload via **Plugins → Add New → Upload Plugin**).
2. Activate **PayAgents for WooCommerce** (requires WordPress 6.2+, PHP 7.4+, WooCommerce 8.0+).
3. Go to **WooCommerce → PayAgents**:
   - Paste your PayAgents API key (`pa_live_...`).
   - Select your **Settlement Mode** and enter your settlement address if using non-custodial payouts.
   - Set your **Stock & Rate Hold TTL** (default: `900` seconds / 15 minutes).
   - Click **Save & Connect Store to PayAgents** (calls `POST /v1/stores/connect` and stores your `store_id` + `webhook_secret`).
4. Open the **Readiness Check** tab to confirm:
   - `/llms.txt` and `/.well-known/x402` are reachable.
   - `/wp-json/payagents/v1/products` is not blocked by WAF/security rules.
   - `POST /wp-json/payagents/v1/checkout` returns `Cache-Control: no-store` without CDN caching (`CF-Cache-Status` not `HIT`).
   - `Authorization: L402 ...` passthrough works (`/wp-json/payagents/v1/auth-check`). If this check fails on Apache/CGI/FastCGI hosting, add this line inside your `.htaccess` `mod_rewrite` block (WordPress already reads `REDIRECT_HTTP_AUTHORIZATION`):
     ```apache
     RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
     ```
   - Shipping zones and product metadata (price, description, weight, GTIN) are configured.

---

## Settlement Modes

| Mode | Description | Non-Custodial |
| :--- | :--- | :--- |
| `managed` (default) | Funds credit your PayAgents account balance in USD. | No |
| `lightning_address` | Generates BOLT11 invoices directly via your LNURL-pay Lightning address (`you@domain.com`). | Yes |
| `usdc_address` | Sets `payTo` in x402 `PaymentRequirements` directly to your Base Mainnet (`eip155:8453`) EVM address. | Yes |
| `btcpay_greenfield` | Reserved interface in PayAgents backend for **v1.1** (rejected with `btcpay_not_yet_supported` in v1). | Planned (v1.1) |

---

## Protocol Compatibility

* **Discovery (Free, Cacheable):**
  * `GET /llms.txt` — Store summary, categories, top products, and checkout instructions (appends to existing `/llms.txt` if present).
  * `GET /.well-known/x402` — Optional capability manifest (`draft-hawkins-x402-dns-discovery-00`).
  * `GET /wp-json/payagents/v1/openapi.json` — OpenAPI 3.1 schema.
  * `GET /wp-json/payagents/v1/products` & `/products/{sku}` — Rich, comparable catalog for "find me the right product" requests:
    * **Simple and variable products.** Each product has `type`, `brand` (WooCommerce Brands or a `brand` attribute), `categories`, `attributes` (e.g. Material, Heel height), `rating` (average + count), `price_minor` or `price_range`, `on_sale`/`regular_price_minor`, stock, image, GTIN. Detail adds full description, tags, all images (max 5), weight, dimensions, and a `store` block (currency, units, returns/terms/privacy policy URLs).
    * **Variations** (sizes, colours, widths…) appear as `matching_variations`, each with its own `sku` (or `<parent sku>:<variation id>` when the merchant set none), `attributes`, price and stock.
    * **Filters:** `search`, `category`, `min_price`, `max_price` (decimals, store currency), `in_stock`, and attribute filters `attr_<name>=<value>` (case-insensitive; attribute name or `pa_` slug). Example: `?search=shoe&attr_size=9&attr_width=wide&attr_color=black&min_price=50&max_price=60&in_stock=true`. With filters, `matching_variations` lists only options satisfying all of them; up to 300 candidate products are scanned (`scan_truncated` flags larger catalogs — combine with `search`/`category`).
    * Integer minor-unit prices throughout.
* **Pointers from human-facing pages** (agents usually read the page they land on and don't guess `/llms.txt`; all are off until the store is connected):
  * **Visible note for AI assistants (merchant-controlled):** a small, centred footer line on every page, including the homepage — *"Shopping with an AI assistant? It can browse and order from this store directly. Instructions for AI assistants: https://…/llms.txt"*. Written for shoppers: no payment, crypto or PayAgents wording (agents get rails and endpoints from `/llms.txt`). Settings → *AI Assistant Note*: **footer only** (default), **footer + a short line under the price on product pages** (`(SKU …)`, classic hook or after the main product's Price block on block themes, once per page), or **off**. The footer wording can be replaced with the merchant's own; the catalog link is always kept. Product-page line is skipped for out-of-stock, unpurchasable, non-simple or agent-hidden products. This visible line is what text-only fetchers (e.g. Claude's web fetch) actually read; with "off", the invisible signals below still apply.
  * `<link rel="alternate" type="text/markdown" href="/llms.txt">` in the `<head>` of every front-end page.
  * HTTP `Link: </llms.txt>; rel="alternate"; type="text/markdown"` on shop, product, category and cart pages.
  * schema.org `BuyAction` (`potentialAction`, `EntryPoint` with `httpMethod: POST` to the checkout endpoint and the SKU) added to Product JSON-LD — ours, or WooCommerce core / Yoast / Rank Math markup via their filters (never overwrites an existing `potentialAction`; falls back to the queried product when `global $product` isn't set yet; skipped for out-of-stock products).
  * **Customer-facing payment method title** is neutral — *"AI assistant checkout"* (editable in WooCommerce → Settings → Payments → PayAgents) — in order emails, invoices and My Account. The rail (L402/x402), proof and charge ID stay in the admin-only order note and order meta.
  * `robots.txt` allows user-initiated fetchers (`Claude-User`, `Claude-SearchBot`, `ChatGPT-User`, `Perplexity-User`) on the discovery paths alongside the crawler groups.
* **Single-Round-Trip 402 Checkout (`POST /wp-json/payagents/v1/checkout`):**
  * **Choosing an option:** `items[].sku` can be a simple product SKU, a variation SKU, `<parent sku>:<variation id>`, or a variable product SKU plus `attributes` (e.g. `{"sku":"SHOE-1","qty":1,"attributes":{"Size":"9","Width":"Wide","Color":"Black"}}`, case-insensitive). Missing, ambiguous or unmatched options return `400 variation_required` / `400 variation_ambiguous` / `404 variation_not_found` with an `options` list the agent can pick from. "Any …" variations take the requested value onto the order line.
  * **x402 v2 (Primary):** Advertises base64 `Payment-Required` (`x402Version: 2`, `scheme: "exact"`, `network: "eip155:8453"`, USDC Base `0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913`, `extra: { name: "USD Coin", version: "2", chargeId, orderId }`). Accepts `Payment-Signature` (v2) and `X-Payment` (v1).
  * **L402 (Bitcoin Lightning):** Advertises `WWW-Authenticate: L402 macaroon="...", invoice="..."` with HMAC-signed caveats (`charge_id`, `store_id`, `payment_hash`, `expires_at`). Accepts `Authorization: L402 <macaroon>:<preimage>`.
  * **Correlation without custom headers:** Generic 402 wallets only echo standard x402 (`accepted.extra.chargeId`) or L402 (`macaroon` caveat `charge_id`) fields.
  * **Idempotency & Integer Math:** `sha256(method + path + canonical_json + store_id)` reuses live pending orders and rate-locked quotes; all fiat/crypto amounts use integer minor units or atomic strings.
* **Instant digital purchase (`GET|POST /wp-json/payagents/v1/buy/{sku}`):** for virtual/downloadable products (each listed with `"digital": true` and its `buy_url`). The plain request answers `402` with the price and a fresh charge, and creates no WooCommerce order. Repeating it with the payment proof creates and completes the order and returns the item itself: `delivery.downloads` (WooCommerce download links) and `delivery.notes` (the product's purchase note, e.g. a licence key). No shipping address is needed; `?email=` is optional (otherwise a non-deliverable placeholder is used). One charge per request, so a proof only ever unlocks its own purchase; a `charge.paid` webhook creates the order if the buyer pays but never comes back.
* **Webhooks (`POST /wp-json/payagents/v1/webhook`):**
  * Verified via `X-PayAgents-Signature: sha256=<hex>` (`HMAC-SHA256(webhook_secret, "${timestamp}.${rawBody}")`) and `X-PayAgents-Timestamp` (<= 5 min skew).
  * Handles `charge.paid` (backup order completion) and `charge.expired` (cancels pending order and releases reserved stock).

---

## Known Limitations (v1)

* **Simple and variable products only:** subscriptions, grouped/bundle/external products and coupons are rejected cleanly with `400 unsupported_product_type`. Virtual/downloadable items can also be bought instantly via `/buy/{sku}`.
* **Agent-only checkout:** The `PayAgents (L402/x402)` gateway is intentionally hidden from human web checkout in v1 (`is_available()` returns `false`).
* **Refunds:** Payments are final. Refund by sending the amount back from your wallet (or via PayAgents support for managed settlement), then record it in WooCommerce with **Refund → Refund manually**. See the readme.txt FAQ.
* **Mainnet only:** x402 targets Base Mainnet (`eip155:8453`) and L402 targets mainnet Lightning.

---

## Phase 2: Bazaar Discovery

Bazaar catalog indexing (`extensions.bazaar`) is deferred to Phase 2. `POST /v1/charge/challenge` provides an optional `extensions` passthrough hook (omitted by default) for future use.

Open questions to resolve before implementing Bazaar discovery:
1. **Exact Field Names & Validation:** Confirm the latest CDP Facilitator AJV schema requirements for `extensions.bazaar.info` (`input.bodyType`, `input.body`, `output.example`) and `extensions.bazaar.schema` (JSON Schema Draft 2020-12) for multi-SKU e-commerce checkouts.
2. **When CDP Catalogs Routes:** Determine whether CDP Bazaar indexes `POST /wp-json/payagents/v1/checkout` on first `402` probe or only after a verified on-chain settlement with matching `paymentPayload.resource`.
3. **Dynamic Pricing Representation:** Standard x402 Bazaar entries expect static or bounded per-endpoint pricing, whereas WooCommerce cart totals vary dynamically by SKU, quantity, shipping zone, and tax rate. Decide how Bazaar metadata advertises variable cart totals (or per-SKU proxy endpoints).

---

## Local Testing & Demo Scripts

* **Coding standards:** `phpcs` (WordPress standard, ruleset in `phpcs.xml.dist`).
* **PHPUnit unit tests:**
  ```bash
  composer install
  composer test
  ```
* **Local WordPress + WooCommerce environment:** Use `.wp-env.json` (`npx wp-env start`) or Docker.
* **E2E scripts:** See [scripts/e2e-demo.sh](scripts/e2e-demo.sh), [scripts/generic-x402-fetch.mjs](scripts/generic-x402-fetch.mjs), and [scripts/claude-desktop-demo.md](scripts/claude-desktop-demo.md).
