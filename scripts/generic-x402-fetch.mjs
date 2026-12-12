/**
 * E2E 2: Generic x402 Buyer Script (@x402/fetch) — zero PayAgents code on the buyer side.
 *
 * Usage:
 *   npm install @x402/fetch @x402/evm viem
 *   BUYER_PRIVATE_KEY=0x... STORE_URL=https://shop.example.com SKU=TEE-BLK node scripts/generic-x402-fetch.mjs
 */

import { wrapFetchWithPayment, x402Client } from '@x402/fetch';
import { registerExactEvmScheme } from '@x402/evm/exact/client';
import { privateKeyToAccount } from 'viem/accounts';

const privateKey = process.env.BUYER_PRIVATE_KEY;
const storeUrl = (process.env.STORE_URL || 'https://shop.example.com').replace(/\/+$/, '');
const sku = process.env.SKU || 'TEE-BLK';

if (!privateKey) {
  console.error('BUYER_PRIVATE_KEY env var is required (Base Mainnet USDC funded wallet).');
  process.exit(1);
}

const signer = privateKeyToAccount(privateKey);
const client = new x402Client();
registerExactEvmScheme(client, { signer });

const fetchWithPay = wrapFetchWithPayment(fetch, client);

const checkoutBody = {
  items: [{ sku, qty: 1 }],
  email: 'x402-buyer@example.com',
  shipping_address: {
    name: 'Generic x402 Wallet',
    line1: '123 Main Street',
    city: 'Bengaluru',
    state: 'KA',
    postcode: '560001',
    country: 'IN',
  },
};

console.log(`1. Calling ${storeUrl}/wp-json/payagents/v1/checkout via stock @x402/fetch...`);
const res = await fetchWithPay(`${storeUrl}/wp-json/payagents/v1/checkout`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify(checkoutBody),
});

const data = await res.json();
console.log(`2. Response HTTP ${res.status}:`);
console.log(JSON.stringify(data, null, 2));

if (!res.ok) {
  process.exit(1);
}
console.log(`SUCCESS: Order #${data.order_id} completed via ${data.rail} with zero PayAgents client code!`);
