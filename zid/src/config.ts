/**
 * Configuration loaded from environment variables.
 * See README.md for how to obtain each value.
 *
 * PRIVATE integration: tokens come from the merchant's OWN custom app on the
 * Zid partner dashboard (this bridge is not App Store distributable — crypto
 * payment apps do not pass Zid review due to SAMA restrictions).
 */

export interface Config {
  // --- Zid custom-app / partner credentials ---
  /**
   * Partner "Authorization" token (JWT) issued by Zid for the app.
   * Sent verbatim as the `Authorization` header (already includes/needs the
   * Bearer scheme — we add "Bearer " if it is missing).
   */
  zidAuthorizationToken: string;
  /**
   * Store access token (a.k.a. manager token) sent as `X-Manager-Token`.
   * Obtainable via OAuth (oauth.zid.sa) or generated in the store admin panel.
   */
  zidManagerToken: string;
  /** OAuth client credentials — only needed if refresh is used. */
  zidClientId: string;
  zidClientSecret: string;
  zidRefreshToken: string;
  zidTokenUrl: string;      // https://oauth.zid.sa/oauth/token
  zidApiBase: string;       // https://api.zid.sa/v1
  /**
   * Order status to set on the Zid order once crypto payment confirms.
   * Zid's change-order-status accepts: new|preparing|ready|indelivery|
   * delivered|cancelled (plus custom status codes). There is NO public API
   * to flip payment_status to "paid" directly, so we advance the order
   * workflow instead. Default: preparing.
   */
  zidPaidOrderStatus: string;
  /**
   * Shared secret required as ?token= on our inbound Zid webhook URL.
   * Zid does not sign webhooks with an HMAC; this token (plus optional
   * Basic auth configured at webhook registration) is our authenticity check.
   */
  zidWebhookToken: string;

  // --- Paygate (our crypto gateway) credentials ---
  paygateBaseUrl: string;   // e.g. https://paygate.love
  paygateApiKey: string;    // sent as X-Api-Key on /v1/checkouts
  paygateApiSecret: string; // verifies our webhook X-Signature (hmac_sha256)

  // --- This app ---
  publicUrl: string;        // externally reachable base URL of THIS service
  port: number;
  /** Fallback currency if an order arrives without one (ISO code, e.g. SAR). */
  defaultCurrency: string;
}

function req(name: string): string {
  const v = process.env[name];
  if (!v) throw new Error(`Missing required env var: ${name}`);
  return v;
}

export function loadConfig(): Config {
  return {
    zidAuthorizationToken: req('ZID_AUTHORIZATION_TOKEN'),
    zidManagerToken: req('ZID_MANAGER_TOKEN'),
    zidClientId: process.env.ZID_CLIENT_ID || '',
    zidClientSecret: process.env.ZID_CLIENT_SECRET || '',
    zidRefreshToken: process.env.ZID_REFRESH_TOKEN || '',
    zidTokenUrl: process.env.ZID_TOKEN_URL || 'https://oauth.zid.sa/oauth/token',
    zidApiBase: (process.env.ZID_API_BASE || 'https://api.zid.sa/v1').replace(/\/+$/, ''),
    zidPaidOrderStatus: process.env.ZID_PAID_ORDER_STATUS || 'preparing',
    zidWebhookToken: req('ZID_WEBHOOK_TOKEN'),

    paygateBaseUrl: req('PAYGATE_BASE_URL').replace(/\/+$/, ''),
    paygateApiKey: req('PAYGATE_API_KEY'),
    paygateApiSecret: req('PAYGATE_API_SECRET'),

    publicUrl: req('PUBLIC_URL').replace(/\/+$/, ''),
    port: parseInt(process.env.PORT || '8791', 10),
    defaultCurrency: process.env.DEFAULT_CURRENCY || 'SAR',
  };
}
