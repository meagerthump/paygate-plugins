<?php
// vim: set ts=4 sw=4 sts=4 et:

/**
 * Paygate crypto payments processor
 *
 * @category  X-Cart 5
 * @author    Paygate <support@paygate.love>
 * @copyright Copyright (c) 2026 Paygate
 * @license   https://opensource.org/licenses/MIT MIT
 * @link      https://paygate.love/
 */

namespace XLite\Module\Paygate\Crypto\Model\Payment\Processor;

/**
 * Paygate processor
 *
 * Redirect-style (web based) processor: a checkout is created on the Paygate
 * side via REST API and the customer is redirected to the hosted checkout page.
 *
 * API contract:
 *   POST {base_url}/v1/checkouts  (header: X-Api-Key)
 *     {"amount","quote_currency","order_id","callback_url","success_url"}
 *   -> {"checkout_url": "..."}
 *
 * Webhook: POST to callback URL, raw JSON body, header X-Signature =
 * hash_hmac('sha256', raw_body, api_secret). Body:
 *   {"invoice": {"id","order_id","status"}}
 */
class Paygate extends \XLite\Model\Payment\Base\WebBased
{
    /**
     * Hosted checkout URL received from the Paygate API
     *
     * @var string
     */
    protected $checkoutUrl;

    /**
     * Get operation types
     *
     * @return array
     */
    public function getOperationTypes()
    {
        return array(
            self::OPERATION_SALE,
        );
    }

    /**
     * Get settings widget or template
     *
     * @return string Widget class name or template path
     */
    public function getSettingsWidget()
    {
        return 'modules/Paygate/Crypto/config.tpl';
    }

    /**
     * Check - payment method is configured or not
     *
     * @param \XLite\Model\Payment\Method $method Payment method
     *
     * @return boolean
     */
    public function isConfigured(\XLite\Model\Payment\Method $method)
    {
        return parent::isConfigured($method)
            && $method->getSetting('api_key')
            && $method->getSetting('api_secret')
            && $method->getSetting('base_url');
    }

    /**
     * Returns the list of settings available for this payment processor
     *
     * @return array
     */
    public function getAvailableSettings()
    {
        return array(
            'api_key',
            'api_secret',
            'base_url',
        );
    }

    /**
     * Get return type: simple HTTP redirect back into the store
     *
     * @return string
     */
    public function getReturnType()
    {
        return self::RETURN_TYPE_HTTP_REDIRECT;
    }

    /**
     * Process customer's return from the Paygate checkout page.
     *
     * The return does NOT confirm the payment: crypto payments are confirmed
     * asynchronously via the signed webhook (processCallback). If the webhook
     * has not arrived yet, the transaction is left in PENDING state.
     *
     * @param \XLite\Model\Payment\Transaction $transaction Return-owner transaction
     *
     * @return void
     */
    public function processReturn(\XLite\Model\Payment\Transaction $transaction)
    {
        parent::processReturn($transaction);

        if ($this->isTransactionFinished($transaction)) {
            // Already completed/failed by the webhook - do not touch it
            return;
        }

        if (\XLite\Core\Request::getInstance()->cancel) {
            $this->setDetail('cancel', 'Customer has canceled checkout', 'Cancel');
            $this->transaction->setNote('Customer has canceled checkout');
            $this->transaction->setStatus($transaction::STATUS_FAILED);

        } else {
            // Wait for the signed webhook confirmation
            $this->transaction->setStatus($transaction::STATUS_PENDING);
            $this->transaction->setNote(
                'Waiting for cryptocurrency payment confirmation from Paygate'
            );
        }
    }

    /**
     * Process Paygate webhook (server-to-server callback).
     *
     * Verifies HMAC-SHA256 signature of the raw request body against the
     * X-Signature header using the api_secret setting. Invalid signature
     * results in HTTP 401 and the transaction is left untouched.
     *
     * @param \XLite\Model\Payment\Transaction $transaction Callback-owner transaction
     *
     * @return void
     */
    public function processCallback(\XLite\Model\Payment\Transaction $transaction)
    {
        parent::processCallback($transaction);

        $rawBody   = $this->getRawInput();
        $signature = isset($_SERVER['HTTP_X_SIGNATURE']) ? $_SERVER['HTTP_X_SIGNATURE'] : '';
        $secret    = (string) $this->getSetting('api_secret');

        $calculated = hash_hmac('sha256', $rawBody, $secret);

        if (
            !$rawBody
            || !$signature
            || !$secret
            || !hash_equals($calculated, $signature)
        ) {
            $this->setDetail('signature_error', 'Webhook signature verification failed', 'Hacking attempt');
            $this->markCallbackRequestAsInvalid('Webhook signature verification failed');

            header('HTTP/1.1 401 Unauthorized');

            return;
        }

        $data = json_decode($rawBody, true);

        if (!is_array($data) || empty($data['invoice']['status'])) {
            $this->markCallbackRequestAsInvalid('Malformed webhook payload');

            return;
        }

        $invoice = $data['invoice'];

        $this->setDetail('paygate_invoice_id', (string) $invoice['id'], 'Paygate invoice ID');
        $this->setDetail('paygate_status', (string) $invoice['status'], 'Paygate invoice status');

        $isSuccessStatus = in_array(
            $invoice['status'],
            array('paid', 'overpaid', 'settled'),
            true
        );

        // Idempotency: never touch a finished transaction. Exception: a
        // signature-verified success webhook may complete a transaction that
        // was set FAILED by the customer's "?cancel" return — the on-chain
        // payment is authoritative over the customer's browser navigation.
        if ($this->isTransactionFinished($transaction)
            && !($isSuccessStatus && $transaction::STATUS_FAILED === $transaction->getStatus())
        ) {
            return;
        }

        switch ($invoice['status']) {
            case 'paid':
            case 'overpaid':
            case 'settled':
                $status = $transaction::STATUS_SUCCESS;
                break;

            case 'underpaid':
                $status = $transaction::STATUS_PENDING;
                $this->transaction->setNote(
                    'Invoice is underpaid - manual review required (Paygate invoice '
                    . $invoice['id'] . ')'
                );
                break;

            case 'expired':
            case 'cancelled':
            case 'canceled':
                $status = $transaction::STATUS_FAILED;
                $this->transaction->setNote('Payment ' . $invoice['status']);
                break;

            default:
                // pending / detected / confirming and other intermediate statuses
                $status = $transaction::STATUS_PENDING;
        }

        $this->transaction->setStatus($status);
    }

    /**
     * Do initial payment: create a checkout on the Paygate side and redirect
     * the customer to the hosted checkout page (GET redirect, no form fields).
     *
     * @return string Status code
     */
    protected function doInitialPayment()
    {
        $error = null;
        $this->checkoutUrl = $this->createCheckout($error);

        if ($this->checkoutUrl) {
            $this->logRedirect($this->getFormFields());

            $url = htmlspecialchars($this->checkoutUrl, ENT_QUOTES);

            $page = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta http-equiv="refresh" content="1;url=$url" />
  <script type="text/javascript">window.location.href = '$url';</script>
</head>
<body>
  If you are not redirected within 3 seconds, please <a href="$url">press here</a>.
</body>
</html>
HTML;

            print ($page);

            $status = self::PROLONGATION;

        } else {
            $this->setDetail(
                'checkout_error',
                'Unable to create Paygate checkout: ' . ($error ?: 'unknown error'),
                'Checkout error'
            );

            $this->transaction->setNote('Unable to contact the Paygate payment gateway');

            $status = self::FAILED;
        }

        return $status;
    }

    /**
     * Get redirect form URL
     *
     * @return string
     */
    protected function getFormURL()
    {
        return $this->checkoutUrl;
    }

    /**
     * Get redirect form method
     *
     * @return string
     */
    protected function getFormMethod()
    {
        return self::FORM_METHOD_GET;
    }

    /**
     * Get redirect form fields list (none - plain GET redirect)
     *
     * @return array
     */
    protected function getFormFields()
    {
        return array();
    }

    /**
     * Create checkout via Paygate REST API
     *
     * @param string|null $error Error message (byref) OPTIONAL
     *
     * @return string|null Hosted checkout URL or null on failure
     */
    protected function createCheckout(&$error = null)
    {
        $result = null;

        $payload = array(
            'amount'         => $this->getFormattedPrice($this->transaction->getValue()),
            'quote_currency' => strtoupper($this->getOrder()->getCurrency()->getCode()),
            'order_id'       => (string) $this->transaction->getTransactionId(),
            'callback_url'   => $this->getCallbackURL(null, true),
            'success_url'    => $this->getReturnURL(null, true),
        );

        $ch = curl_init(rtrim($this->getSetting('base_url'), '/') . '/v1/checkouts');

        curl_setopt_array($ch, array(
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => array(
                'Content-Type: application/json',
                'X-Api-Key: ' . $this->getSetting('api_key'),
            ),
        ));

        $response = curl_exec($ch);
        $code     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);

        curl_close($ch);

        if (false === $response) {
            $error = 'cURL error: ' . $curlErr;

        } elseif ($code < 200 || $code >= 300) {
            $error = 'HTTP ' . $code . ': ' . substr((string) $response, 0, 500);

        } else {
            $decoded = json_decode($response, true);

            if (!empty($decoded['checkout_url'])) {
                $result = $decoded['checkout_url'];

            } else {
                $error = 'checkout_url is missing in API response';
            }
        }

        if ($error) {
            \XLite\Logger::getInstance()->log(
                'Paygate payment gateway: checkout creation failed: ' . $error,
                LOG_ERR
            );
        }

        return $result;
    }

    /**
     * Check - transaction is already in a terminal state or not
     *
     * @param \XLite\Model\Payment\Transaction $transaction Transaction
     *
     * @return boolean
     */
    protected function isTransactionFinished(\XLite\Model\Payment\Transaction $transaction)
    {
        return in_array(
            $transaction->getStatus(),
            array($transaction::STATUS_SUCCESS, $transaction::STATUS_FAILED),
            true
        );
    }

    /**
     * Get raw HTTP request body
     *
     * @return string
     */
    protected function getRawInput()
    {
        return (string) file_get_contents('php://input');
    }

    /**
     * Return formatted price
     *
     * @param float $price Price value
     *
     * @return string
     */
    protected function getFormattedPrice($price)
    {
        return sprintf('%.2f', round((double) $price + 0.00000000001, 2));
    }
}
