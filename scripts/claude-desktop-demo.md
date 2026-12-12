# E2E 3: Claude Desktop + `payagents-mcp` Recorded Demo Script

This walkthrough demonstrates an autonomous purchase from a WooCommerce store using **Claude Desktop** connected to `payagents-mcp` (with human-in-the-loop dashboard approval).

## Prerequisites
1. WooCommerce store running with **PayAgents for WooCommerce** activated and connected (`WooCommerce → PayAgents`).
2. At least one simple product in stock (e.g., SKU `COFFEE-250`, priced in store currency).
3. `payagents-mcp` configured in Claude Desktop (`claude_desktop_config.json`) with a buyer `PAYAGENTS_API_KEY` whose policy requires approval above `$0.50` (so the store purchase triggers an approval flow).

## Recorded Demo Steps

### Step 1 — Prompt Claude Desktop
> "Check `https://your-store.example.com/llms.txt` and browse their catalog at `/wp-json/payagents/v1/products`. Buy 1 unit of SKU `COFFEE-250` and ship it to Ada Lovelace, 123 MG Road, Bengaluru, KA 560001, IN, email `ada@example.com`."

### Step 2 — Free Discovery (Zero Payment)
1. Claude fetches `/llms.txt` and `/wp-json/payagents/v1/products` (HTTP `200`, free).
2. Claude identifies `COFFEE-250`, its `price_minor`, stock status, and `POST /wp-json/payagents/v1/checkout`.

### Step 3 — Checkout Triggers 402 & Policy Approval
1. Claude invokes the `pay_url` MCP tool:
   - `url`: `https://your-store.example.com/wp-json/payagents/v1/checkout`
   - `method`: `POST`
   - `body`: `{ "items": [{ "sku": "COFFEE-250", "qty": 1 }], "email": "ada@example.com", "shipping_address": { ... } }`
   - `max_amount`: `"20.00 USD"`
2. PayAgents probes `/checkout`, receives **HTTP 402** (`Payment-Required` + `WWW-Authenticate: L402 ...`), checks the buyer key's policy, and returns **HTTP 202 `requires_approval`** with the PayAgents Dashboard link.
3. In WooCommerce Admin (**WooCommerce → Orders**), the pending order appears with reserved stock.

### Step 4 — Human Approves & Claude Completes Purchase
1. Open `https://app.payagents.io/approvals` and click **Approve**.
2. Tell Claude: `"Approved, please retry the checkout."`
3. Claude re-runs `pay_url` with the exact same `POST /checkout` body (hitting the same idempotency key and locked FX quote).
4. PayAgents settles the x402 / L402 challenge, retries `/checkout` with proof, and WooCommerce returns **HTTP 200**:
   ```json
   {
     "order_id": 1042,
     "status": "paid",
     "total": { "amount": 58882, "display": "588.82", "currency": "INR" },
     "rail": "x402",
     "receipt": { "charge_id": "...", "proof": "0x...", "payment_method": "PayAgents (x402)" }
   }
   ```

### Step 5 — Verify in WooCommerce Admin
1. Refresh **WooCommerce → Orders**.
2. Order `#1042` is now **Processing**, payment method shows **PayAgents (x402)** (or **PayAgents (L402)**), and Order Notes display the rail, transaction/payment hash, and `charge_id`.
