<?php
/**
 * Paygate — crypto payments for Blesta (non-merchant gateway).
 *
 * Thin adapter over Paygate's hosted-checkout HTTP API: create a checkout, redirect
 * the client, and confirm completion via a signed HMAC-SHA256 webhook. The webhook is
 * the source of truth. Blesta invoice context (client id, currency, invoice split) is
 * packed into the checkout order_id so it round-trips back on the webhook.
 */
class Paygate extends NonmerchantGateway
{
    /** @var array */
    private $meta;

    public function __construct()
    {
        $this->loadConfig(dirname(__FILE__) . DS . 'config.json');
        Loader::loadComponents($this, ['Input']);
        Language::loadLang('paygate', null, dirname(__FILE__) . DS . 'language' . DS);
    }

    public function setMeta(array $meta = null)
    {
        $this->meta = $meta;
    }

    /** Encrypt the shared secret at rest. */
    public function encryptableFields()
    {
        return ['api_secret'];
    }

    public function getSettings(array $meta = null)
    {
        $this->view = $this->makeView('settings', 'default', str_replace(ROOTWEBDIR, '', dirname(__FILE__) . DS));
        Loader::loadHelpers($this, ['Form', 'Html']);
        $this->view->set('meta', $meta);
        return $this->view->fetch();
    }

    public function editSettings(array $meta)
    {
        $rules = [
            'api_key' => [
                'empty' => [
                    'rule' => 'isEmpty',
                    'negate' => true,
                    'message' => Language::_('Paygate.!error.api_key.empty', true),
                ],
            ],
            'api_secret' => [
                'empty' => [
                    'rule' => 'isEmpty',
                    'negate' => true,
                    'message' => Language::_('Paygate.!error.api_secret.empty', true),
                ],
            ],
            // optional override; when present it must be an http(s) URL — a typo here would
            // otherwise fail silently at checkout time with a generic "unable to start" error
            'base_url' => [
                'valid' => [
                    'rule' => function ($url) {
                        $url = trim((string) $url);
                        return $url === '' || (bool) preg_match('~^https?://[^\s]+$~i', $url);
                    },
                    'message' => Language::_('Paygate.!error.base_url.valid', true),
                ],
            ],
        ];
        $this->Input->setRules($rules);
        $this->Input->validates($meta);
        return $meta;
    }

    /**
     * Build the payment redirect shown to the client.
     *
     * @param array $contact_info
     * @param float $amount
     * @param array $invoice_amounts
     * @param array $options
     * @return string HTML
     */
    public function buildProcess(array $contact_info, $amount, array $invoice_amounts = null, array $options = null)
    {
        $currency = isset($options['currency']) ? $options['currency'] : 'USD';
        $return_url = isset($options['return_url']) ? $options['return_url'] : '';
        $client_id = isset($contact_info['client_id']) ? $contact_info['client_id'] : (isset($contact_info['id']) ? $contact_info['id'] : '');

        // Pack the Blesta context into order_id so the webhook can reconstruct it.
        $order_id = 'blesta~' . $client_id . '~' . $currency . '~' . $this->serializeInvoices($invoice_amounts);

        $checkout_url = $this->createCheckout($order_id, $amount, $currency, $return_url);

        if ($checkout_url) {
            $btn = htmlspecialchars(Language::_('Paygate.buildprocess.submit', true), ENT_QUOTES);
            $url = htmlspecialchars($checkout_url, ENT_QUOTES);
            return '<form id="paygate_form" action="' . $url . '" method="get">'
                . '<button type="submit" class="btn btn-primary">' . $btn . '</button></form>'
                . '<script type="text/javascript">document.getElementById("paygate_form").submit();</script>';
        }

        $this->Input->setErrors(['api' => ['error' => Language::_('Paygate.!error.checkout', true)]]);
        return null;
    }

    /** Server-to-server webhook — authoritative for payment status. */
    public function validate(array $post)
    {
        $raw = file_get_contents('php://input');
        $secret = isset($this->meta['api_secret']) ? trim((string) $this->meta['api_secret']) : '';
        $sig = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';

        if ($secret === '' || $sig === '' || $raw === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), $sig)) {
            $this->Input->setErrors(['signature' => ['invalid' => Language::_('Paygate.!error.signature', true)]]);
            return;
        }

        $payload = json_decode($raw, true);
        $invoice = (is_array($payload) && isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : null;
        if (!$invoice || empty($invoice['order_id'])) {
            return;
        }

        $parts = explode('~', (string) $invoice['order_id'], 4);
        if (count($parts) < 4 || $parts[0] !== 'blesta') {
            return;
        }
        $client_id = $parts[1];
        $currency = $parts[2];
        $invoices = $this->unserializeInvoices($parts[3]);
        $amount = 0.0;
        foreach ($invoices as $inv) {
            $amount += (float) $inv['amount'];
        }

        return [
            'client_id' => $client_id,
            'amount' => $amount,
            'currency' => $currency,
            'invoices' => $invoices,
            'status' => $this->mapStatus(isset($invoice['status']) ? (string) $invoice['status'] : ''),
            'reference_id' => null,
            'transaction_id' => isset($invoice['id']) ? (string) $invoice['id'] : (string) $invoice['order_id'],
            'parent_transaction_id' => null,
        ];
    }

    /** Client-return handler — never approves on its own; the webhook confirms. */
    public function success(array $post)
    {
        $order_id = isset($_GET['paygate_order']) ? (string) $_GET['paygate_order'] : '';
        $parts = explode('~', $order_id, 4);
        if (count($parts) < 4 || $parts[0] !== 'blesta') {
            return;
        }
        return [
            'client_id' => $parts[1],
            'amount' => null,
            'currency' => $parts[2],
            'invoices' => $this->unserializeInvoices($parts[3]),
            'status' => 'pending',
            'reference_id' => null,
            'transaction_id' => null,
            'parent_transaction_id' => null,
        ];
    }

    /**
     * Pack Blesta invoice_amounts into a delimiter-safe token for order_id.
     *
     * @param array|null $invoice_amounts
     * @return string
     */
    private function serializeInvoices($invoice_amounts)
    {
        $out = [];
        if (is_array($invoice_amounts)) {
            foreach ($invoice_amounts as $inv) {
                // compact [id, amount] pairs (not objects) — the token rides inside order_id, which is
                // embedded whole in the signed checkout URL; a Blesta bulk-pay of many invoices must
                // not balloon it past proxy URL limits
                $out[] = [
                    isset($inv['id']) ? $inv['id'] : (isset($inv['invoice_id']) ? $inv['invoice_id'] : null),
                    isset($inv['amount']) ? (float) $inv['amount'] : 0.0,
                ];
                if (count($out) >= 50) {
                    break; // hard cap — beyond this the URL gets fragile; Blesta bulk-pays are far smaller
                }
            }
        }
        // URL-safe base64 (no '~', '/', '+', '=') so it survives order_id round-trip.
        return rtrim(strtr(base64_encode(json_encode($out)), '+/', '-_'), '=');
    }

    /**
     * Reverse serializeInvoices().
     *
     * @param string $token
     * @return array
     */
    private function unserializeInvoices($token)
    {
        $b64 = strtr((string) $token, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $decoded = json_decode((string) base64_decode($b64), true);
        if (!is_array($decoded)) {
            return [];
        }
        // Accept BOTH shapes: new compact pairs [[id, amount], …] and the legacy 1.0.1 object form
        // [{'id':…,'amount':…}, …] — in-flight checkouts created before an update must still settle.
        $out = [];
        foreach ($decoded as $inv) {
            if (!is_array($inv)) {
                continue;
            }
            if (array_key_exists(0, $inv)) {
                $out[] = ['id' => $inv[0], 'amount' => isset($inv[1]) ? (float) $inv[1] : 0.0];
            } else {
                $out[] = [
                    'id' => isset($inv['id']) ? $inv['id'] : null,
                    'amount' => isset($inv['amount']) ? (float) $inv['amount'] : 0.0,
                ];
            }
        }
        return $out;
    }

    private function mapStatus($status)
    {
        if (in_array($status, ['paid', 'overpaid', 'settled'], true)) {
            return 'approved';
        }
        if (in_array($status, ['expired', 'cancelled', 'canceled'], true)) {
            return 'declined';
        }
        // underpaid → keep pending; requires manual review, never auto-decline/approve.
        return 'pending';
    }

    /** POST /v1/checkouts → checkout_url, or '' on failure. */
    private function createCheckout($order_id, $amount, $currency, $return_url)
    {
        $api_key = isset($this->meta['api_key']) ? trim((string) $this->meta['api_key']) : '';
        if ($api_key === '') {
            return '';
        }
        $base = isset($this->meta['base_url']) ? rtrim(trim((string) $this->meta['base_url']), '/') : '';
        if ($base === '') {
            $base = 'https://paygate.love';
        }

        $success = $return_url;
        if ($success !== '') {
            $success .= (strpos($success, '?') === false ? '?' : '&') . 'paygate_order=' . rawurlencode($order_id);
        }

        $body = json_encode([
            'amount' => number_format((float) $amount, 2, '.', ''),
            'quote_currency' => $currency,
            'order_id' => (string) $order_id,
            'callback_url' => Configure::get('Blesta.gw_callback_url') . Configure::get('Blesta.company_id') . '/paygate/',
            'success_url' => $success,
        ]);

        $ch = curl_init($base . '/v1/checkouts');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'X-Api-Key: ' . $api_key,
            'Content-Type: application/json',
            'Accept: application/json',
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $code < 200 || $code >= 300) {
            $this->log($base . '/v1/checkouts', 'HTTP ' . $code . ': ' . (string) $response, 'output', false);
            return '';
        }
        $data = json_decode($response, true);
        return (is_array($data) && !empty($data['checkout_url'])) ? (string) $data['checkout_url'] : '';
    }
}
