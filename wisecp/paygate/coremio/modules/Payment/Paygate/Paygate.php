<?php
/**
 * Paygate — Crypto Payments, payment gateway module for WISECP.
 *
 * Thin adapter over Paygate's hosted-checkout HTTP API (https://paygate.love).
 * Third-party (redirect) method: creates a checkout via the API and sends the
 * customer to the hosted payment page; a signed webhook marks the invoice paid.
 *
 * Install path: <wisecp-root>/coremio/modules/Payment/Paygate/
 */

class Paygate extends PaymentGatewayModule
{
    function __construct()
    {
        $this->name = __CLASS__;
        parent::__construct();
    }

    public function config_fields()
    {
        return [
            'base_url'   => [
                'name'        => "API Base URL",
                'description' => "Paygate API base URL. Leave as default unless instructed.",
                'type'        => "text",
                'value'       => $this->config["settings"]["base_url"] ?? 'https://paygate.love',
                'placeholder' => "https://paygate.love",
            ],
            'api_key'    => [
                'name'        => "API Key",
                'description' => "Your Paygate API key (Paygate cabinet → Settings → API).",
                'type'        => "text",
                'value'       => $this->config["settings"]["api_key"] ?? '',
                'placeholder' => "pk_...",
            ],
            'api_secret' => [
                'name'        => "API Secret",
                'description' => "Your Paygate API secret, used to verify webhook signatures.",
                'type'        => "password",
                'value'       => $this->config["settings"]["api_secret"] ?? '',
                'placeholder' => "sk_...",
            ],
        ];
    }

    /**
     * Client-area payment step: create a Paygate checkout and hand the
     * customer a redirect to the hosted payment page.
     */
    public function area($params = [])
    {
        $base_url = rtrim(trim($this->config["settings"]["base_url"] ?? ''), '/');
        if ($base_url === '') $base_url = 'https://paygate.love';
        $api_key  = trim($this->config["settings"]["api_key"] ?? '');

        if ($api_key === '') {
            return '<p>Crypto payment is not configured. Please contact us.</p>';
        }

        // Namespace the order id with this install's host so several WISECP
        // deployments can safely share one Paygate account (a signed webhook
        // for install A must not be replayable against install B).
        $host = (string) parse_url((string) $this->links["callback"], PHP_URL_HOST);
        $host = $host !== '' ? preg_replace('/[^a-z0-9.\-]/i', '', $host) : 'wisecp';

        $body = [
            'amount'         => number_format((float) $params["amount"], 2, '.', ''),
            'quote_currency' => $this->currency($params["currency"]),
            'order_id'       => $host . ':' . $this->checkout_id,
            'callback_url'   => $this->links["callback"],
            'success_url'    => $this->links["return"],
        ];

        $ch = curl_init($base_url . '/v1/checkouts');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body),
            CURLOPT_HTTPHEADER     => [
                'X-Api-Key: ' . $api_key,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response  = curl_exec($ch);
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $http_code < 200 || $http_code >= 300) {
            return '<p>' . ($this->lang["error-checkout"] ?? 'Unable to start the crypto payment. Please try again later.') . '</p>';
        }

        $data = json_decode($response, true);
        if (empty($data['checkout_url'])) {
            return '<p>' . ($this->lang["error-checkout"] ?? 'Unable to start the crypto payment. Please try again later.') . '</p>';
        }

        $checkout_url = htmlspecialchars($data['checkout_url'], ENT_QUOTES, 'UTF-8');

        return '
            <div style="text-align:center;">
                <p>' . ($this->lang["redirect-notice"] ?? 'You will be redirected to the secure crypto payment page.') . '</p>
                <form action="' . $checkout_url . '" method="GET" id="paygate-pay-form">
                    <input type="submit" value="' . ($this->lang["pay-button"] ?? 'Pay with Crypto') . '">
                </form>
                <script>document.getElementById("paygate-pay-form").submit();</script>
            </div>';
    }

    /**
     * Webhook receiver. Verifies X-Signature = hex(hmac_sha256(rawBody, api_secret))
     * before acting. Success statuses: paid | overpaid | settled.
     * underpaid → pending (manual review, never auto-paid).
     * expired / cancelled → error (WISECP will not touch an already-paid checkout).
     */
    public function callback()
    {
        $secret = trim($this->config["settings"]["api_secret"] ?? '');
        $raw    = file_get_contents('php://input');
        $sig    = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';

        if ($secret === '' || $sig === '' || $raw === '' || $raw === false) {
            http_response_code(401);
            $this->error = 'Missing signature, secret or body';
            return false;
        }

        $expected = hash_hmac('sha256', $raw, $secret);
        if (!hash_equals($expected, strtolower($sig))) {
            http_response_code(401);
            $this->error = 'Invalid webhook signature';
            return false;
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            $this->error = 'Invalid JSON payload';
            return false;
        }

        // Payload carries both flat fields and a nested "invoice" object.
        $inv = (isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : $payload;

        // order_id is "<host>:<checkout_id>" — validate the host prefix so a
        // signed webhook for another install sharing this Paygate account
        // cannot mark checkouts paid here (cross-install replay guard).
        $order_id = (string) ($inv['order_id'] ?? $payload['order_id'] ?? '');
        $op = explode(':', $order_id);
        if (count($op) >= 2) {
            $expected_host = (string) parse_url((string) $this->links["callback"], PHP_URL_HOST);
            $expected_host = $expected_host !== '' ? preg_replace('/[^a-z0-9.\-]/i', '', $expected_host) : '';
            if ($expected_host !== '' && strtolower((string) $op[0]) !== strtolower($expected_host)) {
                http_response_code(200); // foreign install's event: ack, never process
                $this->error = 'Foreign install order_id: ' . $order_id;
                return false;
            }
        }
        $checkout_id = (int) end($op);
        if (!$checkout_id) {
            $this->error = 'Order id not found in payload';
            return false;
        }

        $checkout = $this->get_checkout($checkout_id);
        if (!$checkout) {
            $this->error = 'Checkout ID unknown: ' . $checkout_id;
            return false;
        }
        $this->set_checkout($checkout);

        $status   = strtolower((string) ($inv['status'] ?? $payload['status'] ?? ''));
        $trans_id = (string) ($inv['id'] ?? $payload['invoice_id'] ?? $order_id);

        $amount_received = $inv['amount_received'] ?? $payload['amount_received'] ?? '';
        $amount_expected = $inv['amount_expected'] ?? $payload['amount_expected'] ?? '';

        $message = [
            'Paygate Invoice ID' => $trans_id,
            'Status'             => $status,
            'Amount Received'    => (string) $amount_received,
            'Amount Expected'    => (string) $amount_expected,
        ];

        switch ($status) {
            case 'paid':
            case 'overpaid':
            case 'settled':
                // No explicit paid{} block: the webhook body carries crypto-asset
                // amounts without the quote currency, so let WISECP settle the
                // checkout for its own invoice total (safe, no mis-currency credit).
                return [
                    'status'           => 'successful',
                    'message'          => $message,
                    'callback_message' => 'ok',
                ];

            case 'underpaid':
                // Never mark paid: leave pending for manual review by the admin.
                $message['Note'] = 'UNDERPAID — manual review required, do not auto-approve.';
                return [
                    'status'           => 'pending',
                    'message'          => $message,
                    'callback_message' => 'underpaid-noted',
                ];

            case 'pending':
            case 'detected':
                return [
                    'status'           => 'pending',
                    'message'          => $message,
                    'callback_message' => 'ok',
                ];

            case 'expired':
            case 'cancelled':
            case 'canceled':
                return [
                    'status'           => 'error',
                    'message'          => $message,
                    'callback_message' => 'ok',
                ];

            default:
                // Unknown/non-terminal event: acknowledge (pending) so Paygate
                // does not retry it forever; nothing is changed on the checkout.
                $message['Note'] = 'Unhandled status — no action taken.';
                return [
                    'status'           => 'pending',
                    'message'          => $message,
                    'callback_message' => 'ignored',
                ];
        }
    }
}
