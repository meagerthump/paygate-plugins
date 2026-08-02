/**
 * Zid <-> Paygate bridge service (PRIVATE integration — see README).
 *
 * Endpoints:
 *   POST /zid/webhook?token=... receives Zid order.create events. Zid does not
 *                         HMAC-sign webhooks, so authenticity = the secret
 *                         token in the registered target_url (timing-safe
 *                         compared) + optional Basic auth set at registration.
 *   POST /paygate/webhook receives our gateway's invoice webhook, verifies
 *                         X-Signature (hmac_sha256 of raw body), and advances
 *                         the Zid order status.
 *   GET  /pay/:orderId    302 redirect -> stored Paygate checkout_url.
 *   GET  /healthz         liveness.
 *
 * Node built-in http only (zero runtime deps). Raw body captured for HMAC.
 */

import * as http from 'http';
import * as crypto from 'crypto';
import { loadConfig, Config } from './config';
import { markOrderPaid, getOrder } from './zid';
import { createCheckout, verifyPaygateSignature, classifyStatus } from './paygate';
import { saveOrderLink, getOrderLink } from './store';

const cfg = loadConfig();

// Single-instance service: serialize webhook processing so concurrent retries
// can't race the check-create-save section (duplicate checkouts) or the
// paid transition. A simple promise chain is enough here.
let chain: Promise<unknown> = Promise.resolve();
function serialized<T>(fn: () => Promise<T>): Promise<T> {
  const next = chain.then(fn, fn);
  chain = next.catch(() => undefined);
  return next;
}

function readBody(req: http.IncomingMessage): Promise<Buffer> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => resolve(Buffer.concat(chunks)));
    req.on('error', reject);
  });
}

function send(res: http.ServerResponse, code: number, body: unknown): void {
  const payload = typeof body === 'string' ? body : JSON.stringify(body);
  res.writeHead(code, { 'Content-Type': typeof body === 'string' ? 'text/plain' : 'application/json' });
  res.end(payload);
}

/** Normalize any numeric/string amount to a 2-decimal string for Paygate. */
function amountStr(v: unknown): string {
  const n = typeof v === 'number' ? v : parseFloat(String(v));
  if (!isFinite(n)) throw new Error(`Bad amount: ${v}`);
  return n.toFixed(2);
}

/** Timing-safe compare of the webhook URL token. */
function tokenOk(given: string | null, expected: string): boolean {
  if (!given) return false;
  const a = Buffer.from(given, 'utf8');
  const b = Buffer.from(expected, 'utf8');
  if (a.length !== b.length) return false;
  return crypto.timingSafeEqual(a, b);
}

async function handleZidWebhook(cfg: Config, url: URL, raw: Buffer, res: http.ServerResponse) {
  if (!tokenOk(url.searchParams.get('token'), cfg.zidWebhookToken)) {
    return send(res, 401, { error: 'invalid token' });
  }
  let evt: any;
  try { evt = JSON.parse(raw.toString('utf8')); } catch { return send(res, 400, { error: 'bad json' }); }

  // Zid order.create delivers the Order schema. Payload wrapping has varied
  // across doc versions, so accept both a bare order and { order: {...} }.
  const order = evt.order ?? evt;
  const zidOrderId = String(order.id ?? '');
  if (!zidOrderId) return send(res, 400, { error: 'missing order id' });

  // The Zid webhook is UNSIGNED (token-in-URL auth only), so never take money
  // fields from it. Use the payload solely for the order id and re-read the
  // authoritative amount/currency/payment_status via the authenticated API.
  const full = await getOrder(cfg, zidOrderId);
  if (!full) return send(res, 502, { error: 'order fetch failed' });
  if (full.payment_status && full.payment_status !== 'pending') {
    return send(res, 200, { ok: true, ignored: `payment_status=${full.payment_status}` });
  }
  const amount = full.order_total;
  const currency = full.currency_code || cfg.defaultCurrency;

  const paygateOrderId = `zid_${zidOrderId}`;

  // Idempotency: reuse a non-terminal checkout instead of creating a duplicate.
  const existing = await getOrderLink(paygateOrderId);
  if (existing?.checkoutUrl && existing.status !== 'paid') {
    return send(res, 200, { ok: true, payment_url: existing.checkoutUrl, reused: true });
  }
  if (existing?.status === 'paid') {
    return send(res, 200, { ok: true, note: 'order already paid' });
  }

  const checkoutUrl = await createCheckout(cfg, {
    amount: amountStr(amount),
    quoteCurrency: String(currency),
    orderId: paygateOrderId,
    callbackUrl: `${cfg.publicUrl}/paygate/webhook`,
    successUrl: `${cfg.publicUrl}/pay/${encodeURIComponent(paygateOrderId)}/done`,
  });
  await saveOrderLink({ paygateOrderId, zidOrderId, checkoutUrl, status: 'pending' });

  // Surface the buyer link; the merchant sends it to the customer (order
  // notification / manual message) or links GET /pay/:orderId from the store.
  return send(res, 200, { ok: true, payment_url: checkoutUrl, pay_link: `${cfg.publicUrl}/pay/${encodeURIComponent(paygateOrderId)}` });
}

async function handlePaygateWebhook(cfg: Config, raw: Buffer, sig: string | undefined, res: http.ServerResponse) {
  if (!verifyPaygateSignature(raw, sig, cfg.paygateApiSecret)) {
    return send(res, 401, { error: 'invalid signature' });
  }
  let body: any;
  try { body = JSON.parse(raw.toString('utf8')); } catch { return send(res, 400, { error: 'bad json' }); }

  const inv = body.invoice || {};
  const paygateOrderId = String(inv.order_id ?? '');
  const status = String(inv.status ?? '');
  const link = await getOrderLink(paygateOrderId);
  if (!link) return send(res, 200, { ok: true, note: 'unknown order, ignored' });

  const outcome = classifyStatus(status);
  if (outcome === 'paid') {
    if (link.status === 'paid') {
      // Replayed webhook for an order we already marked paid: acknowledge only.
      return send(res, 200, { ok: true, outcome, note: 'already paid' });
    }
    await markOrderPaid(cfg, link.zidOrderId);
    await saveOrderLink({ ...link, status: 'paid' });
  } else if (outcome === 'manual') {
    console.warn(`[paygate] underpaid on ${paygateOrderId} -> needs manual review`);
  } else if (outcome === 'cancel') {
    console.warn(`[paygate] ${status} on ${paygateOrderId} -> order left unpaid`);
  }
  return send(res, 200, { ok: true, outcome });
}

const server = http.createServer(async (req, res) => {
  try {
    const url = new URL(req.url || '/', cfg.publicUrl);
    if (req.method === 'GET' && url.pathname === '/healthz') return send(res, 200, { ok: true });

    if (req.method === 'POST' && url.pathname === '/zid/webhook') {
      const raw = await readBody(req);
      return await serialized(() => handleZidWebhook(cfg, url, raw, res));
    }

    if (req.method === 'POST' && url.pathname === '/paygate/webhook') {
      const raw = await readBody(req);
      return await serialized(() => handlePaygateWebhook(cfg, raw, req.headers['x-signature'] as string | undefined, res));
    }

    // Redirect helper: /pay/:orderId -> 302 to the stored checkout URL.
    // /pay/:orderId/done is the success landing after payment.
    if (req.method === 'GET' && url.pathname.startsWith('/pay/')) {
      if (url.pathname.endsWith('/done')) {
        return send(res, 200, 'Thank you. Your payment is being confirmed on-chain.');
      }
      const orderId = decodeURIComponent(url.pathname.slice('/pay/'.length));
      const link = await getOrderLink(orderId);
      if (!link?.checkoutUrl) return send(res, 404, { error: 'not found' });
      res.writeHead(302, { Location: link.checkoutUrl });
      return res.end();
    }

    return send(res, 404, { error: 'not found' });
  } catch (e: any) {
    // Log details server-side only; never echo upstream error bodies to callers.
    console.error(e);
    return send(res, 500, { error: 'internal error' });
  }
});

server.listen(cfg.port, () => {
  console.log(`Zid<->Paygate bridge listening on :${cfg.port} (public: ${cfg.publicUrl})`);
});
