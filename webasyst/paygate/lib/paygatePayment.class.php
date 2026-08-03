<?php

/**
 *
 * @author Paygate
 * @name Paygate
 * @description Paygate cryptocurrency payments (paygate.love)
 * @link https://paygate.love
 *
 * Plugin settings parameters must be specified in file lib/config/settings.php
 * @property-read string $api_key    Paygate API key
 * @property-read string $api_secret Paygate webhook secret (HMAC)
 * @property-read string $base_url   Paygate API base URL
 */
class paygatePayment extends waPayment implements waIPayment
{
    /**
     * Paid statuses reported by the Paygate gateway.
     */
    const STATUS_PAID = array('paid', 'overpaid', 'settled');

    /**
     * @var string
     */
    private $order_id;

    /**
     * Decoded webhook payload (invoice object).
     * @var array
     */
    private $invoice = array();

    /**
     * Raw webhook body used for HMAC verification.
     * @var string
     */
    private $raw_body = '';

    /**
     * Crypto payments can be quoted in any fiat currency; the gateway converts.
     *
     * @return bool
     */
    public function allowedCurrency()
    {
        return true;
    }

    /**
     * Returns array of transaction operations supported by payment gateway.
     *
     * @return array
     */
    public function supportedOperations()
    {
        return array(
            self::OPERATION_AUTH_CAPTURE,
        );
    }

    /**
     * Generates payment form HTML code.
     *
     * Creates a Paygate checkout via API and renders a form redirecting
     * the customer to the hosted checkout page.
     *
     * @param array $payment_form_data Array of POST request data received from payment form
     * @param waOrder $order_data Object containing all available order-related information
     * @param bool $auto_submit Whether payment form data must be automatically submitted
     * @return string Payment form HTML
     * @throws waException
     */
    public function payment($payment_form_data, $order_data, $auto_submit = false)
    {
        $order = waOrder::factory($order_data);

        if (!$this->api_key) {
            throw new waException('Paygate plugin is not configured: API key is empty');
        }

        $total = $order->tax_included == false && $order->tax ? $order->tax + $order->total : $order->total;

        $payload = array(
            'amount'         => number_format($total, 2, '.', ''),
            'quote_currency' => $order->currency,
            // packing order number with app and merchant ids for unique identification
            // of current payment method (parsed back in callbackInit)
            'order_id'       => $this->app_id.':'.$this->merchant_id.':'.$order->id,
            // URL to be used by payment gateway for sending webhook notifications
            'callback_url'   => $this->getRelayUrl(),
            // customer return URL to be used upon successful payment
            'success_url'    => $this->getAdapter()->getBackUrl(waAppPayment::URL_SUCCESS, $order),
        );

        $response = $this->apiRequest('/v1/checkouts', $payload);

        if (empty($response['checkout_url'])) {
            throw new waException('Paygate: gateway did not return checkout_url');
        }

        $view = wa()->getView();
        $view->assign(
            array(
                'checkout_url' => $response['checkout_url'],
                'auto_submit'  => $auto_submit,
                'plugin'       => $this,
            )
        );

        return $view->fetch($this->path.'/templates/payment.html');
    }

    /**
     * Plugin initialization for processing callbacks received from payment gateway.
     *
     * Webhook is a JSON POST body {"invoice":{"id","order_id","status"}};
     * order_id has the form "app_id:merchant_id:order_id" as packed in payment().
     *
     * @param array $request Request data array ($_REQUEST)
     * @return waPayment
     * @throws waPaymentException
     */
    protected function callbackInit($request)
    {
        $this->raw_body = file_get_contents('php://input');
        $data = json_decode($this->raw_body, true);

        if (!is_array($data) || empty($data['invoice']) || !is_array($data['invoice'])) {
            throw new waPaymentException('Invalid webhook payload', 400);
        }
        $this->invoice = $data['invoice'];

        $order_id = ifset($this->invoice['order_id']);
        $match = explode(':', (string)$order_id, 3);
        if (count($match) === 3 && strlen($match[0]) && strlen($match[1]) && strlen($match[2])) {
            $this->app_id = $match[0];
            $this->merchant_id = $match[1];
            $this->order_id = $match[2];
        } else {
            throw new waPaymentException('Invalid order id', 400);
        }

        return parent::callbackInit($request);
    }

    /**
     * Actual processing of callbacks (webhooks) from Paygate.
     *
     * Verifies HMAC-SHA256 signature of the raw request body against the
     * X-Signature header, then maps invoice status to app callbacks.
     *
     * @param array $request Request data array ($_REQUEST) received from gateway
     * @return array
     * @throws waPaymentException
     * @throws waException
     */
    protected function callbackHandler($request)
    {
        if (!$this->order_id) {
            throw new waPaymentException('Invalid order id', 400);
        }
        if (!$this->api_secret) {
            throw new waPaymentException('Paygate plugin is not configured: webhook secret is empty', 500);
        }

        // signature verification: reject the request without any state changes on failure
        $signature = (string)waRequest::server('HTTP_X_SIGNATURE');
        $expected = hash_hmac('sha256', $this->raw_body, $this->api_secret);
        if (!strlen($signature) || !hash_equals($expected, $signature)) {
            throw new waPaymentException('Invalid signature', 401);
        }

        if (empty($this->invoice['id']) || empty($this->invoice['status'])) {
            throw new waPaymentException('Invalid webhook payload', 400);
        }

        $status = strtolower((string)$this->invoice['status']);

        $transaction_data = $this->formalizeData($this->invoice);
        $callback = null;

        if (in_array($status, self::STATUS_PAID, true)) {
            // full payment received (or better): accept the order
            $transaction_data['state'] = self::STATE_CAPTURED;
            $callback = self::CALLBACK_PAYMENT;
        } elseif ($status === 'underpaid') {
            // partial payment: only add a note to order log for manual review
            $transaction_data['state'] = self::STATE_VERIFIED;
            $transaction_data['view_data'] = _w('Underpaid invoice — manual review required');
            $callback = self::CALLBACK_NOTIFY;
        } elseif (in_array($status, array('expired', 'cancelled', 'canceled'), true)) {
            $transaction_data['state'] = self::STATE_CANCELED;
            $callback = self::CALLBACK_CANCEL;
        } else {
            // unknown / intermediate statuses (pending, detected, ...) — just log
            $transaction_data['view_data'] = sprintf(_w('Invoice status: %s'), $status);
            $callback = self::CALLBACK_NOTIFY;
        }

        // idempotency: skip if a transaction with this native_id has already been processed
        if (!$this->isDuplicate($transaction_data)) {
            $transaction_data['order_id'] = $this->order_id;
            $transaction_data['plugin'] = $this->id;

            $transaction_data = $this->saveTransaction($transaction_data, $this->invoice);
            $result = $this->execAppCallback($callback, $transaction_data);
            if (!empty($result['error'])) {
                throw new waPaymentException('Callback processing error: '.$result['error'], 403);
            }
        }

        echo 'ok';
        return array(
            'template' => false,
        );
    }

    /**
     * Checks whether transaction with the same native_id was already saved.
     *
     * @param array $transaction_data
     * @return bool
     */
    protected function isDuplicate($transaction_data)
    {
        $transaction_model = new waTransactionModel();
        $res = $transaction_model->getByFields(
            array(
                'plugin'      => $this->id,
                'app_id'      => $this->app_id,
                'merchant_id' => $this->merchant_id,
                'native_id'   => $transaction_data['native_id'],
            )
        );
        return (bool)$res;
    }

    /**
     * Converts raw invoice data received from payment gateway to acceptable format.
     *
     * @param array $invoice Invoice object from webhook payload
     * @return array Formalized transaction data
     */
    protected function formalizeData($invoice)
    {
        $transaction_data = parent::formalizeData(null);

        $status = strtolower((string)ifset($invoice['status']));

        // native_id is the gateway invoice id: paid/overpaid/settled share one id
        // so a repeated success webhook is deduplicated; non-payment events get
        // a status suffix so a later "paid" for the same invoice is not swallowed
        $native_id = (string)ifset($invoice['id']);
        if (!in_array($status, self::STATUS_PAID, true)) {
            $native_id .= ':'.$status;
        }
        $transaction_data['native_id'] = $native_id;
        $transaction_data['type'] = self::OPERATION_AUTH_CAPTURE;

        // The webhook reports amount_received / amount_expected (there is no
        // plain "amount" field): prefer what was actually received.
        if (isset($invoice['amount_received']) && strlen((string)$invoice['amount_received'])) {
            $transaction_data['amount'] = $invoice['amount_received'];
        } elseif (isset($invoice['amount_expected'])) {
            $transaction_data['amount'] = $invoice['amount_expected'];
        }
        if (isset($invoice['quote_currency'])) {
            $transaction_data['currency_id'] = $invoice['quote_currency'];
        } elseif (isset($invoice['currency'])) {
            $transaction_data['currency_id'] = $invoice['currency'];
        }

        return $transaction_data;
    }

    /**
     * Sends a JSON POST request to the Paygate API.
     *
     * @param string $path API path, e.g. /v1/checkouts
     * @param array $payload Request body
     * @return array Decoded JSON response
     * @throws waException
     */
    private function apiRequest($path, $payload)
    {
        if (!extension_loaded('curl') || !function_exists('curl_init')) {
            throw new waException('PHP extension cURL not available');
        }

        $url = rtrim($this->base_url ? $this->base_url : 'https://paygate.love', '/').$path;
        $body = json_encode($payload);

        $ch = curl_init();
        if (!$ch) {
            throw new waException('curl init error');
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'X-Api-Key: '.$this->api_key,
            'Content-Length: '.strlen($body),
        ));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_USERAGENT, sprintf('Webasyst %s plugin', $this->id));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);

        $response = curl_exec($ch);
        $errno = curl_errno($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno) {
            throw new waException('Paygate API connection error: curl errno '.$errno);
        }
        if ($http_code < 200 || $http_code >= 300) {
            throw new waException('Paygate API error: HTTP '.$http_code);
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            throw new waException('Paygate API error: invalid JSON response');
        }
        return $decoded;
    }
}
