# Paygate plugins

Official open-source payment plugins for [Paygate](https://paygate.love) — accept
USDT, USDC, BTC, TON, TRON and 40+ coins across 25+ networks directly in your store
or billing panel.

Each plugin is a **thin adapter** over the public Paygate HTTP API. It does only four
things, and you can read every line here:

1. creates a checkout via `POST /v1/checkouts`,
2. redirects the customer to the hosted Paygate payment page,
3. verifies the webhook signature (`X-Signature`, HMAC-SHA256 over the raw body),
4. marks the order paid.

No private keys, no custody, no hidden calls — the plugin never touches funds. All
payment processing happens on Paygate; the plugin just talks to the API with **your**
store API key and secret.

## Plugins

All 22 adapters below are implemented and live in this repo.

| Platform | Folder | Status |
|---|---|---|
| WordPress · WooCommerce | [`woocommerce/`](./woocommerce) | ✅ Ready (v1.0.1) |
| WHMCS (8.11–9.0) | [`whmcs/`](./whmcs) | ✅ Ready |
| OpenCart 3.x | [`opencart/`](./opencart) | ✅ Ready |
| PrestaShop 1.7/8 | [`prestashop/`](./prestashop) | ✅ Ready (v1.0.1) |
| Magento 2 / Adobe Commerce | [`magento/`](./magento) | ✅ Ready |
| CS-Cart 4.x | [`cs-cart/`](./cs-cart) | ✅ Ready (v1.0.1) |
| Blesta 5.x / 6.0 | [`blesta/`](./blesta) | ✅ Ready (v1.0.1) |
| HostBill (free API bridge) | [`hostbill/`](./hostbill) | ✅ Ready |
| Webasyst | [`webasyst/`](./webasyst) | ✅ Ready (v1.0.1) |
| Azuriom | [`azuriom/`](./azuriom) | ✅ Ready |
| FOSSBilling | [`fossbilling/`](./fossbilling) | ✅ Ready |
| BoxBilling | [`boxbilling/`](./boxbilling) | ✅ Ready |
| Paymenter | [`paymenter/`](./paymenter) | ✅ Ready |
| XenForo 2.x | [`xenforo/`](./xenforo) | ✅ Ready (v1.0.1) |
| Invision Community | [`invision/`](./invision) | ✅ Ready (v1.0.1) |
| vBulletin 4 + 5 | [`vbulletin/`](./vbulletin) | ✅ Ready |
| X-Cart 5 | [`xcart/`](./xcart) | ✅ Ready |
| Zen Cart | [`zencart/`](./zencart) | ✅ Ready |
| osCommerce 2.3 | [`oscommerce/`](./oscommerce) | ✅ Ready |
| VirtueMart (Joomla) | [`virtuemart/`](./virtuemart) | ✅ Ready (v1.0.1) |
| Drupal Commerce | [`drupal-commerce/`](./drupal-commerce) | ✅ Ready |
| Easy Digital Downloads | [`edd/`](./edd) | ✅ Ready (v1.0.1) |

## Install

Download the latest packaged `.zip` from your Paygate dashboard
(**Cabinet → 🧩 Plugins**) or from [paygate.love/plugins](https://paygate.love/plugins),
then install it the normal way for your platform. Paste your **API key** and **secret**
(from **Store → Settings**) into the plugin settings.

Full setup guides: <https://paygate.love/docs>

## Security

The webhook handler must verify the `X-Signature` header before acting on any event —
see the `verify` / signature-check logic in each plugin. Never fulfil an order while the
invoice payload's `test` flag is `true`.

Found an issue? Open one here, or email `support@paygate.love`.

## License

[MIT](./LICENSE) — use, fork and adapt freely.
