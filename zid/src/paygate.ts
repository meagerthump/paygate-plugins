/**
 * Paygate (our crypto gateway) client + webhook verification.
 *
 * Create checkout:
 *   POST {base_url}/v1/checkouts
 *   header X-Api-Key: <api_key>
 *   body  { amount, quote_currency, order_id, callback_url, success_url }
 *         amount is a STRING with 2 decimals.
 *   resp  { checkout_url }
 *
 * Inbound webhook from Paygate:
 *   header X-Signature: hex( HMAC_SHA256(rawBody, api_secret) )
 *   body   { invoice: { id, order_id, status } }
 *   statuses: paid|overpaid|settled = paid; underpaid = manual; expired|cancelled = cancel
 */

import * as crypto from 'crypto';
import { Config } from './config';

export interface CreateCheckoutArgs {
  amount: string;          // 2-decimal string
  quoteCurrency: string;
  orderId: string;
  callbackUrl: string;
  successUrl: string;
}

export async function createCheckout(cfg: Config, a: CreateCheckoutArgs): Promise<string> {
  const res = await fetch(`${cfg.paygateBaseUrl}/v1/checkouts`, {
    method: 'POST',
    headers: {
      'X-Api-Key': cfg.paygateApiKey,
      'Content-Type': 'application/json',
      Accept: 'application/json',
    },
    signal: AbortSignal.timeout(15000),
    body: JSON.stringify({
      amount: a.amount,
      quote_currency: a.quoteCurrency,
      order_id: a.orderId,
      callback_url: a.callbackUrl,
      success_url: a.successUrl,
    }),
  });
  if (!res.ok) throw new Error(`Paygate create checkout failed: ${res.status} ${await res.text()}`);
  const j = (await res.json()) as { checkout_url: string };
  if (!j.checkout_url) throw new Error('Paygate response missing checkout_url');
  return j.checkout_url;
}

export function verifyPaygateSignature(rawBody: Buffer, signature: string | undefined, secret: string): boolean {
  if (!signature) return false;
  const expected = crypto.createHmac('sha256', secret).update(rawBody).digest('hex');
  const a = Buffer.from(expected, 'utf8');
  const b = Buffer.from(signature, 'utf8');
  if (a.length !== b.length) return false;
  return crypto.timingSafeEqual(a, b);
}

export type Outcome = 'paid' | 'manual' | 'cancel' | 'ignore';

export function classifyStatus(status: string): Outcome {
  switch (status) {
    case 'paid':
    case 'overpaid':
    case 'settled':
      return 'paid';
    case 'underpaid':
      return 'manual';
    case 'expired':
    case 'cancelled':
      return 'cancel';
    default:
      return 'ignore';
  }
}
