/**
 * Zid Merchant API client.
 *
 * Auth (docs.zid.sa/authorization): every Merchant API call carries BOTH
 *   Authorization:    Bearer <partner JWT "Authorization" token>
 *   X-Manager-Token:  <store access_token (manager token)>
 * Tokens are issued via OAuth2 authorization-code at https://oauth.zid.sa
 * (token endpoint https://oauth.zid.sa/oauth/token) and live ~1 year; the
 * manager token can also be generated from the store admin panel.
 *
 * Endpoints used (docs.zid.sa):
 *   GET  /v1/managers/store/orders/{order-id}/view          (View Order)
 *   POST /v1/managers/store/orders/{order-id}/change-order-status
 *        body { order_status } — allowed: new|preparing|ready|indelivery|
 *        delivered|cancelled (custom status codes also accepted)
 *   POST /v1/managers/webhooks                              (Create Webhook)
 *        body { event, target_url, original_id, ... }
 *
 * NOTE: payment_status (pending|paid|refunded|voided) is READ-ONLY via the
 * public API — there is no documented endpoint to set it to "paid". We
 * therefore advance order_status (configurable) when crypto payment confirms.
 */

import { Config } from './config';

/** Strip ?token=... style secrets from any upstream text before throwing/logging. */
function redact(text: string): string {
  return text.replace(/([?&]token=)[^&\s"']+/gi, '$1***');
}

function authHeaders(cfg: Config): Record<string, string> {
  const auth = cfg.zidAuthorizationToken.startsWith('Bearer ')
    ? cfg.zidAuthorizationToken
    : `Bearer ${cfg.zidAuthorizationToken}`;
  return {
    Authorization: auth,
    'X-Manager-Token': cfg.zidManagerToken,
    Accept: 'application/json',
    'Accept-Language': 'en',
  };
}

/** Fetch full order details (amount/currency when the webhook payload is thin). */
export async function getOrder(cfg: Config, zidOrderId: string): Promise<any> {
  const res = await fetch(`${cfg.zidApiBase}/managers/store/orders/${encodeURIComponent(zidOrderId)}/view`, {
    headers: authHeaders(cfg),
    signal: AbortSignal.timeout(15000),
  });
  if (!res.ok) throw new Error(`Zid get order failed: ${res.status} ${redact(await res.text())}`);
  const j = (await res.json()) as any;
  return j.order ?? j;
}

/**
 * Mark the order as paid from the merchant's point of view by advancing its
 * order_status (default "preparing"). See module header for why we cannot set
 * payment_status directly.
 */
export async function markOrderPaid(cfg: Config, zidOrderId: string): Promise<void> {
  const res = await fetch(
    `${cfg.zidApiBase}/managers/store/orders/${encodeURIComponent(zidOrderId)}/change-order-status`,
    {
      method: 'POST',
      headers: { ...authHeaders(cfg), 'Content-Type': 'application/json' },
      signal: AbortSignal.timeout(15000),
      body: JSON.stringify({ order_status: cfg.zidPaidOrderStatus }),
    },
  );
  if (!res.ok) throw new Error(`Zid change-order-status failed: ${res.status} ${redact(await res.text())}`);
}

/**
 * Register the order.create webhook pointing back at this bridge.
 * One-time setup helper (invoked via `node dist/zid.js register <original_id>`
 * or from README curl). Zid does not HMAC-sign webhook deliveries, so the
 * target URL embeds our ZID_WEBHOOK_TOKEN as a query token.
 */
export async function registerOrderWebhook(cfg: Config, originalId: string): Promise<any> {
  const res = await fetch(`${cfg.zidApiBase}/managers/webhooks`, {
    method: 'POST',
    headers: { ...authHeaders(cfg), 'Content-Type': 'application/json' },
    signal: AbortSignal.timeout(15000),
    body: JSON.stringify({
      event: 'order.create',
      target_url: `${cfg.publicUrl}/zid/webhook?token=${encodeURIComponent(cfg.zidWebhookToken)}`,
      original_id: originalId,
    }),
  });
  if (!res.ok) throw new Error(`Zid create webhook failed: ${res.status} ${redact(await res.text())}`);
  return res.json();
}

// Tiny CLI: `node dist/zid.js register <original_id>`
if (require.main === module) {
  const [cmd, originalId] = process.argv.slice(2);
  if (cmd === 'register' && originalId) {
    // Lazy import to avoid config requirements when used as a library.
    const { loadConfig } = require('./config') as typeof import('./config');
    registerOrderWebhook(loadConfig(), originalId)
      .then((r: any) => console.log('Webhook registered: id=%s', r?.webhook?.id ?? r?.id ?? '?'))
      .catch((e) => { console.error(e.message); process.exit(1); });
  } else {
    console.error('Usage: node dist/zid.js register <original_id (your app id)>');
    process.exit(1);
  }
}
