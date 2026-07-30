# Paygate — payment plugin for Webasyst / Shop-Script

Accept cryptocurrency payments via [Paygate](https://paygate.love) in any Webasyst app that supports payment plugins (Shop-Script, etc.).

## Installation / Установка

Copy the `paygate` directory into your Webasyst installation:

```
<webasyst root>/wa-plugins/payment/paygate/
```

so that the class file is at `wa-plugins/payment/paygate/lib/paygatePayment.class.php`.

RU: скопируйте каталог `paygate` в `wa-plugins/payment/paygate/` корня установки Webasyst.

## Enabling / Включение

Shop-Script: **Магазин → Настройки → Оплата → Добавить способ оплаты → Paygate**
(EN: **Store → Settings → Payment → Add payment method → Paygate**).

## Settings / Настройки

| Setting | Meaning |
|---|---|
| **API key** (`api_key`) | Paygate merchant API key; sent as `X-Api-Key` header |
| **Webhook secret** (`api_secret`) | HMAC-SHA256 secret for verifying webhook signatures |
| **API base URL** (`base_url`) | Default `https://paygate.love` |

## Flow / Как работает

1. At checkout, `payment()` POSTs to `{base_url}/v1/checkouts` with JSON
   `{"amount","quote_currency","order_id":"app_id:merchant_id:order_id","callback_url","success_url"}`.
   `callback_url` is the framework relay URL (`getRelayUrl()`, i.e. `payments.php/paygate/...`).
2. The response `{checkout_url}` is rendered as a redirect form (auto-submit during checkout).
3. Paygate sends webhooks (JSON POST `{"invoice":{"id","order_id","status",...}}`) to the relay URL
   with an `X-Signature` header = `hash_hmac('sha256', raw_body, api_secret)`.
4. `callbackInit()` parses `invoice.order_id` (`app_id:merchant_id:order_id`) to route the callback
   to the correct app/plugin instance; `callbackHandler()` verifies the signature
   (`hash_equals`, constant-time) and dispatches the app callback.

## Status mapping / Маппинг статусов

| Invoice status | Webasyst callback | Transaction state |
|---|---|---|
| `paid`, `overpaid`, `settled` | `CALLBACK_PAYMENT` | `STATE_CAPTURED` (order paid) |
| `underpaid` | `CALLBACK_NOTIFY` | `STATE_VERIFIED` + note "manual review required" |
| `expired`, `cancelled` | `CALLBACK_CANCEL` | `STATE_CANCELED` |
| anything else | `CALLBACK_NOTIFY` | note in order log only |

## Idempotency / Идемпотентность

Deduplication uses `wa_transaction.native_id` (checked via `waTransactionModel::getByFields`):

- payment events (`paid`/`overpaid`/`settled`) share `native_id = <invoice id>` — a repeated or
  follow-up success webhook for the same invoice is processed exactly once;
- non-payment events use `native_id = <invoice id>:<status>` so that e.g. an `underpaid` note does
  not swallow a later `paid` for the same invoice.

## Security / Безопасность

- Webhook signature is mandatory: raw request body (`php://input`) is HMAC-SHA256'd with the
  webhook secret and compared to `X-Signature` via `hash_equals`; on mismatch the plugin throws
  `waPaymentException` with code 401 and makes **no** state changes.
- The order is never marked paid from the browser redirect — only from a verified webhook.
- `api_secret` uses a password field in settings; keep it out of logs/backups.
- `locale/.htaccess` denies direct web access (as in stock Webasyst plugins).

## Uncertainties / Неуверенности

- **HTTP status of error responses**: `waPaymentException` codes (400/401) are passed as exception
  codes; whether the framework maps them to the HTTP response status depends on the wa version's
  `payments.php` dispatcher. The gateway should treat any non-`ok` body as failure and retry.
- **`underpaid` state**: `STATE_VERIFIED` is used as a neutral "money seen, not complete" state;
  stock plugins vary here. The order is intentionally not moved to paid.
- **Icons**: `img/paygate16.png` and `img/paygate.png` referenced in `lib/config/plugin.php` are not
  included — drop real logo files into `img/` (missing icons are cosmetic only).
- **`allowedCurrency()` returns `true`** (all currencies), same as the stock `cash` plugin; the
  gateway is expected to accept any ISO-4217 `quote_currency` the store is configured with.
- Exact `checkout_url` follow-up (customer cancel return): the contract has no `cancel_url`; the
  customer who abandons checkout simply returns to the store manually.
