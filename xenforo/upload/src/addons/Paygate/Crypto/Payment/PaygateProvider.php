<?php

namespace Paygate\Crypto\Payment;

use XF\Entity\PaymentProfile;
use XF\Entity\PurchaseRequest;
use XF\Mvc\Controller;
use XF\Payment\AbstractProvider;
use XF\Payment\CallbackState;
use XF\Purchasable\Purchase;

/**
 * Paygate (paygate.love) crypto payment provider for XenForo 2.2 / 2.3.
 *
 * Flow:
 *  - initiatePayment: POST {base_url}/v1/checkouts (X-Api-Key) -> redirect to checkout_url
 *  - webhook: raw JSON body + X-Signature = hex hmac_sha256(rawBody, api_secret)
 *    payload: {"invoice": {"id": "...", "order_id": "<request_key>", "status": "paid|..."}}
 *
 * Status mapping:
 *  paid | overpaid | settled  -> PAYMENT_RECEIVED (upgrade activated)
 *  underpaid                  -> no action, logged for manual review
 *  expired | cancelled        -> no action, informational log
 */
class PaygateProvider extends AbstractProvider
{
    protected const DEFAULT_BASE_URL = 'https://paygate.love';

    public function getTitle(): string
    {
        return 'Paygate — Crypto Payments';
    }

    /**
     * @param array $options
     * @param mixed $errors
     * @return bool
     */
    public function verifyConfig(array &$options, &$errors = [])
    {
        $options = array_replace([
            'api_key' => '',
            'api_secret' => '',
            'base_url' => self::DEFAULT_BASE_URL
        ], $options);

        $options['api_key'] = trim((string) $options['api_key']);
        $options['api_secret'] = trim((string) $options['api_secret']);
        $options['base_url'] = rtrim(trim((string) $options['base_url']), '/');

        if ($options['base_url'] === '')
        {
            $options['base_url'] = self::DEFAULT_BASE_URL;
        }

        if ($options['api_key'] === '' || $options['api_secret'] === '')
        {
            $errors[] = \XF::phrase('paygate_crypto_you_must_enter_api_key_and_secret');

            return false;
        }

        if (!preg_match('#^https://#i', $options['base_url']))
        {
            $errors[] = \XF::phrase('paygate_crypto_base_url_must_be_https');

            return false;
        }

        return true;
    }

    /**
     * @return string
     */
    public function getCallbackUrl()
    {
        return \XF::options()->boardUrl . '/payment_callback.php?_xfProvider=' . $this->providerId;
    }

    protected function getBaseUrl(PaymentProfile $paymentProfile): string
    {
        $baseUrl = trim((string) ($paymentProfile->options['base_url'] ?? ''));

        return $baseUrl !== '' ? rtrim($baseUrl, '/') : self::DEFAULT_BASE_URL;
    }

    /**
     * @param PurchaseRequest $purchaseRequest
     * @param Purchase $purchase
     * @return array
     */
    protected function getPaymentParams(PurchaseRequest $purchaseRequest, Purchase $purchase)
    {
        return [
            'amount' => number_format((float) $purchase->cost, 2, '.', ''),
            'quote_currency' => strtoupper((string) $purchase->currency),
            'order_id' => $purchaseRequest->request_key,
            'callback_url' => $this->getCallbackUrl(),
            'success_url' => $purchase->returnUrl
        ];
    }

    /**
     * @param Controller $controller
     * @param PurchaseRequest $purchaseRequest
     * @param Purchase $purchase
     * @return \XF\Mvc\Reply\AbstractReply
     */
    public function initiatePayment(Controller $controller, PurchaseRequest $purchaseRequest, Purchase $purchase)
    {
        $paymentProfile = $purchase->paymentProfile;
        $params = $this->getPaymentParams($purchaseRequest, $purchase);

        $error = null;
        $response = $this->sendCheckoutRequest($paymentProfile, $params, $error);

        $checkoutUrl = is_array($response) ? ($response['checkout_url'] ?? null) : null;

        if (!is_string($checkoutUrl) || !preg_match('#^https?://#i', $checkoutUrl))
        {
            \XF::logError(sprintf(
                '[Paygate] Checkout creation failed for purchase request %s: %s',
                $purchaseRequest->request_key,
                $error ?: 'no checkout_url in response'
            ));

            return $controller->error(\XF::phrase('paygate_crypto_checkout_creation_failed'));
        }

        return $controller->redirect($checkoutUrl);
    }

    /**
     * Creates a checkout via POST {base_url}/v1/checkouts.
     *
     * @param PaymentProfile $paymentProfile
     * @param array $params
     * @param string|null $error
     * @return array|null decoded JSON response or null on failure
     */
    protected function sendCheckoutRequest(PaymentProfile $paymentProfile, array $params, &$error = null)
    {
        $url = $this->getBaseUrl($paymentProfile) . '/v1/checkouts';
        $apiKey = (string) ($paymentProfile->options['api_key'] ?? '');

        $body = json_encode($params);
        if ($body === false)
        {
            $error = 'Could not encode request body';

            return null;
        }

        $ch = curl_init($url);
        if ($ch === false)
        {
            $error = 'Could not initialise cURL';

            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Api-Key: ' . $apiKey
            ]
        ]);

        $raw = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($raw))
        {
            $error = 'cURL error: ' . ($curlError ?: 'unknown');

            return null;
        }

        $decoded = json_decode($raw, true);

        if ($httpCode < 200 || $httpCode >= 300)
        {
            $apiMessage = is_array($decoded)
                ? (string) ($decoded['error'] ?? $decoded['message'] ?? '')
                : '';
            $error = 'HTTP ' . $httpCode . ($apiMessage !== '' ? ': ' . $apiMessage : '');

            return null;
        }

        if (!is_array($decoded))
        {
            $error = 'Invalid JSON response';

            return null;
        }

        return $decoded;
    }

    /**
     * @param \XF\Http\Request $request
     * @return CallbackState
     */
    public function setupCallback(\XF\Http\Request $request)
    {
        $state = new CallbackState();

        $rawBody = $request->getInputRaw();
        $state->inputRaw = $rawBody;
        $state->signature = strtolower(trim((string) $request->getServer('HTTP_X_SIGNATURE')));

        $payload = json_decode($rawBody, true);
        $invoice = (is_array($payload) && isset($payload['invoice']) && is_array($payload['invoice']))
            ? $payload['invoice']
            : [];

        $state->transactionId = (string) ($invoice['id'] ?? '');
        $state->requestKey = (string) ($invoice['order_id'] ?? '');
        $state->invoiceStatus = strtolower((string) ($invoice['status'] ?? ''));
        $state->ip = $request->getIp();

        return $state;
    }

    /**
     * @param CallbackState $state
     * @return bool
     */
    public function validateCallback(CallbackState $state)
    {
        $purchaseRequest = $state->getPurchaseRequest();

        if (!$state->requestKey || !$purchaseRequest)
        {
            $state->logType = 'error';
            $state->logMessage = 'Webhook does not contain a recognised purchase request.';
            $state->httpCode = 404;

            return false;
        }

        $paymentProfile = $state->getPaymentProfile();
        if (!$paymentProfile)
        {
            $state->logType = 'error';
            $state->logMessage = 'Webhook does not map to a valid payment profile.';
            $state->httpCode = 404;

            return false;
        }

        $apiSecret = (string) ($paymentProfile->options['api_secret'] ?? '');

        if ($apiSecret === ''
            || $state->signature === ''
            || !hash_equals(hash_hmac('sha256', (string) $state->inputRaw, $apiSecret), $state->signature)
        )
        {
            $state->logType = 'error';
            $state->logMessage = 'Invalid webhook signature (X-Signature HMAC mismatch).';
            $state->httpCode = 401;

            return false;
        }

        return true;
    }

    /**
     * @param CallbackState $state
     * @return bool
     */
    public function validateTransaction(CallbackState $state)
    {
        if (!$state->transactionId)
        {
            $state->logType = 'info';
            $state->logMessage = 'No invoice ID in webhook. No action to take.';

            return false;
        }

        // parent checks xf_payment_provider_log for an already-processed
        // transaction_id + log_type, giving us idempotent webhook handling
        return parent::validateTransaction($state);
    }

    /**
     * @param CallbackState $state
     * @return bool
     */
    public function validateCost(CallbackState $state)
    {
        // The checkout amount is created server-side by this add-on from the
        // purchase request itself (amount + quote_currency), and the webhook
        // is authenticated by HMAC over the raw body. Underpayments are
        // reported via the "underpaid" status and are not confirmed here.
        return true;
    }

    /**
     * @param CallbackState $state
     * @return void
     */
    public function getPaymentResult(CallbackState $state)
    {
        switch ($state->invoiceStatus)
        {
            case 'paid':
            case 'overpaid':
            case 'settled':
                $state->paymentResult = CallbackState::PAYMENT_RECEIVED;
                break;

            case 'underpaid':
                $state->logType = 'error';
                $state->logMessage = sprintf(
                    'Invoice %s is UNDERPAID — manual review required (no upgrade activated).',
                    $state->transactionId
                );
                break;

            case 'expired':
            case 'cancelled':
            case 'canceled':
                $state->logType = 'info';
                $state->logMessage = sprintf(
                    'Invoice %s %s without payment. No action taken.',
                    $state->transactionId,
                    $state->invoiceStatus
                );
                break;

            default:
                $state->logType = 'info';
                $state->logMessage = sprintf(
                    'Unhandled invoice status "%s" for invoice %s. No action taken.',
                    $state->invoiceStatus,
                    $state->transactionId
                );
                break;
        }
    }

    /**
     * @param CallbackState $state
     * @return void
     */
    public function prepareLogData(CallbackState $state)
    {
        $payload = json_decode((string) $state->inputRaw, true);

        $state->logDetails = [
            'payload' => is_array($payload) ? $payload : (string) $state->inputRaw,
            'status' => $state->invoiceStatus,
            'ip' => $state->ip
        ];
    }

    /**
     * @param PaymentProfile $paymentProfile
     * @param mixed $unit
     * @param mixed $amount
     * @param mixed $result
     * @return bool
     */
    public function supportsRecurring(PaymentProfile $paymentProfile, $unit, $amount, &$result = self::ERR_NO_RECURRING)
    {
        $result = self::ERR_NO_RECURRING;

        return false;
    }

    /**
     * @return string
     */
    public function getApiEndpoint()
    {
        return self::DEFAULT_BASE_URL;
    }
}
