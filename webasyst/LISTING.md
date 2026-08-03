# Webasyst Store listing — Paygate (payment plugin)

**Product ID:** paygate
**Type:** Payment plugin (waPayment::TYPE_ONLINE)
**Version:** 1.0.1
**Price:** Free
**Logo:** plugins/listing/graphics/paygate-pg-256.png (official PG mark)
**Archive:** downloads/paygate-webasyst-1.0.1.tar.gz (root dir `paygate/`)

## Name
Paygate — Crypto Payments

## Short description (EN)
Accept cryptocurrency payments (USDT, BTC, ETH, TON, TRX and more) in Shop-Script via Paygate. Non-custodial, low fees, no chargebacks.

## Short description (RU)
Приём криптовалютных платежей (USDT, BTC, ETH, TON, TRX и др.) в Shop-Script через Paygate. Non-custodial, низкие комиссии, без чарджбэков.

## Full description (EN)
Paygate lets your Shop-Script store accept crypto payments directly to your own wallet (non-custodial). The plugin creates a Paygate checkout for each order, redirects the customer to pay in the coin of their choice, and confirms the order automatically via a signed (HMAC-SHA256) webhook. Underpayments are held for review; overpayments/paid settle the order. Works with any coin Paygate supports.

Settings: API key (X-Api-Key), Webhook secret (HMAC), API base URL (https://paygate.love).

## Full description (RU)
Paygate позволяет магазину Shop-Script принимать криптовалюту напрямую на свой кошелёк (non-custodial). Плагин создаёт checkout Paygate для каждого заказа, отправляет покупателя оплатить выбранной монетой и автоматически подтверждает заказ по подписанному (HMAC-SHA256) вебхуку. Недоплаты — на ревью; оплата/переплата закрывают заказ.

Настройки: API-ключ (X-Api-Key), секрет вебхука (HMAC), базовый URL API (https://paygate.love).

## Requirements
- Shop-Script (Webasyst) with payment-plugin support
- PHP 7.4+
- A Paygate merchant account (paygate.love) for API key + webhook secret
