#!/usr/bin/env bash
# E2E 1 & 4 verification script:
#   1) Free discovery checks (/llms.txt, /.well-known/x402, /products)
#   2) Initial POST /checkout -> 402 (assert Cache-Control: no-store, Payment-Required, WWW-Authenticate)
#   3) Retrying identical POST /checkout with proof header (or verifying Cloudflare bypass)

set -euo pipefail

STORE_URL="${STORE_URL:-https://your-woo-store.example.com}"
SKU="${SKU:-TEE-BLK}"

echo "=== 1. Free Discovery ==="
curl -fsS -I "${STORE_URL}/llms.txt" | grep -iE "200|content-type"
curl -fsS "${STORE_URL}/.well-known/x402" | head -c 300 && echo ""
curl -fsS "${STORE_URL}/wp-json/payagents/v1/products" | head -c 400 && echo ""

echo "=== 2. Checkout 402 Challenge (must NOT be cached) ==="
PAYLOAD=$(cat <<JSON
{
  "items": [{"sku": "${SKU}", "qty": 1}],
  "email": "agent@example.com",
  "shipping_address": {
    "name": "Ada Lovelace",
    "line1": "123 MG Road",
    "city": "Bengaluru",
    "state": "KA",
    "postcode": "560001",
    "country": "IN"
  }
}
JSON
)

RESP_HEADERS=$(mktemp)
RESP_BODY=$(mktemp)
HTTP_CODE=$(curl -sS -D "${RESP_HEADERS}" -o "${RESP_BODY}" -w "%{http_code}" \
  -X POST "${STORE_URL}/wp-json/payagents/v1/checkout" \
  -H "Content-Type: application/json" \
  -d "${PAYLOAD}")

echo "HTTP Status: ${HTTP_CODE}"
cat "${RESP_HEADERS}"
echo "Body:"
cat "${RESP_BODY}"
echo ""

if [ "${HTTP_CODE}" != "402" ]; then
  echo "ERROR: Expected HTTP 402, got ${HTTP_CODE}"
  exit 1
fi

grep -qi "cache-control:.*no-store" "${RESP_HEADERS}" || { echo "ERROR: Missing Cache-Control: no-store"; exit 1; }
grep -qi "payment-required:" "${RESP_HEADERS}" || { echo "ERROR: Missing Payment-Required header"; exit 1; }
grep -qi "www-authenticate:.*L402" "${RESP_HEADERS}" || { echo "ERROR: Missing WWW-Authenticate L402 header"; exit 1; }

if grep -qi "cf-cache-status:.*HIT" "${RESP_HEADERS}"; then
  echo "ERROR: Cloudflare cached the 402 response!"
  exit 1
fi

echo "PASS: Discovery is free and 402 challenge is uncached with both x402 & L402 headers."
rm -f "${RESP_HEADERS}" "${RESP_BODY}"
