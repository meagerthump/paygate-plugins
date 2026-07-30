<?php
/**
 * Paygate payment adapter for BoxBilling.
 *
 * Accept cryptocurrency payments via Paygate (https://paygate.love).
 * A thin wrapper over the Paygate hosted-checkout API:
 *   - creates a checkout via POST {base_url}/v1/checkouts and redirects the client
 *   - receives signed webhooks (X-Signature: hex HMAC-SHA256 of the raw body)
 *
 * Install to: bb-library/Payment/Adapter/Paygate.php
 */

class Payment_Adapter_Paygate implements \Box\InjectionAwareInterface
{
    private $config = array();

    protected $di;

    public function setDi($di)
    {
        $this->di = $di;
    }

    public function getDi()
    {
        return $this->di;
    }

    public function __construct($config)
    {
        $this->config = $config;

        if (!function_exists('curl_exec')) {
            throw new Payment_Exception('PHP Curl extension must be enabled in order to use Paygate gateway');
        }

        foreach (array('api_key', 'api_secret') as $key) {
            if (empty($this->config[$key])) {
                throw new Payment_Exception('Payment gateway "Paygate" is not configured properly. Please update configuration parameter "' . $key . '" at "Configuration -> Payments".');
            }
        }
    }

    public static function getConfig()
    {
        return array(
            'supports_one_time_payments' => true,
            'supports_subscriptions'     => false,
            'description'                => 'Accept cryptocurrency payments via Paygate (paygate.love). Get your API key and secret in the Paygate cabinet: Store -> Settings.',
            'form' => array(
                'api_key' => array('text', array(
                    'label' => 'API key (X-Api-Key)',
                )),
                'api_secret' => array('password', array(
                    'label' => 'API secret (webhook HMAC secret)',
                )),
                'base_url' => array('text', array(
                    'label'    => 'Paygate base URL (default: https://paygate.love)',
                    'required' => false,
                )),
            ),
        );
    }

    /**
     * Create a Paygate checkout and redirect the customer to it.
     */
    public function getHtml($api_admin, $invoice_id, $subscription)
    {
        $invoice = $api_admin->invoice_get(array('id' => $invoice_id));

        $amount = number_format((float) $invoice['total'], 2, '.', '');

        // Make sure the IPN can always be matched back to this invoice.
        $callbackUrl = isset($this->config['notify_url']) ? (string) $this->config['notify_url'] : '';
        if ($callbackUrl !== '' && strpos($callbackUrl, 'bb_invoice_id=') === false) {
            $callbackUrl .= (strpos($callbackUrl, '?') !== false ? '&' : '?') . 'bb_invoice_id=' . $invoice_id;
        }

        $successUrl = isset($this->config['thankyou_url']) ? (string) $this->config['thankyou_url'] : '';
        if ($successUrl === '' && isset($this->config['return_url'])) {
            $successUrl = (string) $this->config['return_url'];
        }

        $payload = array(
            'amount'         => $amount,
            'quote_currency' => (string) $invoice['currency'],
            'order_id'       => (string) $invoice_id,
            'callback_url'   => $callbackUrl,
            'success_url'    => $successUrl,
        );

        $response = $this->apiRequest('/v1/checkouts', $payload);

        if (empty($response['checkout_url']) || !is_string($response['checkout_url'])) {
            throw new Payment_Exception('Paygate did not return a checkout URL. Please try again or contact support.');
        }

        $url = htmlspecialchars($response['checkout_url'], ENT_QUOTES, 'UTF-8');

        $html  = '<h2>' . __('Redirecting to the payment page...') . '</h2>' . PHP_EOL;
        $html .= '<a class="bb-button bb-button-submit" href="' . $url . '" id="paygate-pay-link">' . __('Pay with crypto') . '</a>' . PHP_EOL;
        $html .= '<script type="text/javascript">window.location.href = ' . json_encode($response['checkout_url']) . ';</script>';

        return $html;
    }

    /**
     * Process a Paygate webhook (IPN). The webhook is the source of truth.
     */
    public function processTransaction($api_admin, $id, $data, $gateway_id)
    {
        $rawBody = isset($data['http_raw_post_data']) ? (string) $data['http_raw_post_data'] : '';

        $signature = '';
        if (isset($data['server']['HTTP_X_SIGNATURE'])) {
            $signature = (string) $data['server']['HTTP_X_SIGNATURE'];
        } elseif (isset($_SERVER['HTTP_X_SIGNATURE'])) {
            $signature = (string) $_SERVER['HTTP_X_SIGNATURE'];
        }

        $expected = hash_hmac('sha256', $rawBody, (string) $this->config['api_secret']);
        if ($signature === '' || !hash_equals($expected, strtolower(trim($signature)))) {
            http_response_code(401);
            throw new Payment_Exception('Paygate webhook signature is invalid');
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !isset($payload['invoice']) || !is_array($payload['invoice'])) {
            throw new Payment_Exception('Paygate webhook payload is malformed');
        }

        $pgInvoice   = $payload['invoice'];
        $pgInvoiceId = isset($pgInvoice['id']) ? (string) $pgInvoice['id'] : '';
        $status      = isset($pgInvoice['status']) ? strtolower((string) $pgInvoice['status']) : '';
        $orderId     = isset($pgInvoice['order_id']) ? (string) $pgInvoice['order_id'] : '';

        $tx = $api_admin->invoice_transaction_get(array('id' => $id));

        // Link the transaction to the BoxBilling invoice.
        $invoiceId = 0;
        if (!empty($tx['invoice_id'])) {
            $invoiceId = (int) $tx['invoice_id'];
        } elseif ($orderId !== '' && ctype_digit($orderId)) {
            $invoiceId = (int) $orderId;
        } elseif (!empty($data['get']['bb_invoice_id'])) {
            $invoiceId = (int) $data['get']['bb_invoice_id'];
        }

        if ($invoiceId <= 0) {
            throw new Payment_Exception('Paygate webhook could not be matched to an invoice');
        }

        if (empty($tx['invoice_id'])) {
            $api_admin->invoice_transaction_update(array('id' => $id, 'invoice_id' => $invoiceId));
        }
        if (empty($tx['txn_id']) && $pgInvoiceId !== '') {
            $api_admin->invoice_transaction_update(array('id' => $id, 'txn_id' => $pgInvoiceId));
        }
        $api_admin->invoice_transaction_update(array('id' => $id, 'txn_status' => $status, 'type' => 'payment'));

        $invoice = $api_admin->invoice_get(array('id' => $invoiceId));
        $client_id = $invoice['client']['id'];

        switch ($status) {
            case 'paid':
            case 'overpaid':
            case 'settled':
                // Idempotency: never pay the same invoice twice.
                if (isset($invoice['status']) && $invoice['status'] == 'paid') {
                    break;
                }
                if ($pgInvoiceId !== '' && $this->isDuplicate($pgInvoiceId)) {
                    break;
                }

                $bd = array(
                    'id'          => $client_id,
                    'amount'      => $invoice['total'],
                    'description' => 'Paygate transaction ' . ($pgInvoiceId !== '' ? $pgInvoiceId : $id),
                    'type'        => 'Paygate',
                    'rel_id'      => ($pgInvoiceId !== '' ? $pgInvoiceId : (string) $id),
                );
                $api_admin->client_balance_add_funds($bd);
                $api_admin->invoice_pay_with_credits(array('id' => $invoiceId));
                break;

            case 'underpaid':
                // Do NOT pay the invoice; flag for manual review and stop here.
                $api_admin->invoice_transaction_update(array(
                    'id'         => $id,
                    'status'     => 'received',
                    'error'      => 'Paygate invoice ' . $pgInvoiceId . ' is underpaid - manual review required',
                    'updated_at' => date('Y-m-d H:i:s'),
                ));
                return;

            case 'expired':
            case 'cancelled':
            case 'canceled':
                // Nothing to pay; just record the final gateway status.
                break;

            default:
                // Intermediate/unknown statuses (pending, detected, ...) - record and wait.
                $api_admin->invoice_transaction_update(array(
                    'id'         => $id,
                    'status'     => 'received',
                    'updated_at' => date('Y-m-d H:i:s'),
                ));
                return;
        }

        $d = array(
            'id'         => $id,
            'error'      => '',
            'error_code' => '',
            'status'     => 'processed',
            'updated_at' => date('Y-m-d H:i:s'),
        );
        $api_admin->invoice_transaction_update($d);
    }

    /**
     * Has another transaction with this Paygate invoice id already been processed?
     */
    private function isDuplicate($pgInvoiceId)
    {
        if (empty($this->di)) {
            return false;
        }

        $sql = 'SELECT id
                FROM transaction
                WHERE txn_id = :transaction_id
                  AND status = :transaction_status
                LIMIT 2';

        $bindings = array(
            ':transaction_id'     => $pgInvoiceId,
            ':transaction_status' => 'processed',
        );

        $rows = $this->di['db']->getAll($sql, $bindings);

        return count($rows) > 0;
    }

    /**
     * POST JSON to the Paygate API.
     *
     * @param string $path
     * @param array  $payload
     * @return array
     */
    private function apiRequest($path, array $payload)
    {
        $base = isset($this->config['base_url']) ? rtrim((string) $this->config['base_url'], '/') : '';
        if ($base === '') {
            $base = 'https://paygate.love';
        }
        $url = $base . $path;

        $ch = curl_init($url);
        if ($ch === false) {
            throw new Payment_Exception('Unable to initialize HTTP client');
        }

        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'X-Api-Key: ' . $this->config['api_key'],
            'Content-Type: application/json',
            'Accept: application/json',
        ));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

        $body    = curl_exec($ch);
        $errno   = curl_errno($ch);
        $error   = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            throw new Payment_Exception('Paygate API connection failed: ' . $error);
        }

        $decoded = json_decode((string) $body, true);
        if ($httpCode < 200 || $httpCode >= 300) {
            $message = (is_array($decoded) && isset($decoded['error'])) ? (string) $decoded['error'] : ('HTTP ' . $httpCode);
            throw new Payment_Exception('Paygate API error: ' . $message);
        }

        if (!is_array($decoded)) {
            throw new Payment_Exception('Paygate API returned an invalid response');
        }

        return $decoded;
    }
}
