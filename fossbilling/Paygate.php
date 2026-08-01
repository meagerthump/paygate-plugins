<?php

declare(strict_types=1);
/**
 * Paygate payment adapter for FOSSBilling.
 *
 * Accept cryptocurrency payments via Paygate (https://paygate.love).
 * A thin wrapper over the Paygate hosted-checkout API:
 *   - creates a checkout via POST {base_url}/v1/checkouts and redirects the client
 *   - receives signed webhooks (X-Signature: hex HMAC-SHA256 of the raw body)
 *
 * Requires PHP 8.1+ and FOSSBilling 0.6+.
 */

use FOSSBilling\InjectionAwareInterface;
use Pimple\Container;

class Payment_Adapter_Paygate extends Payment_AdapterAbstract implements InjectionAwareInterface
{
    protected ?Container $di = null;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Container
    {
        return $this->di;
    }

    public function __construct(private $config)
    {
        foreach (['api_key', 'api_secret'] as $key) {
            if (empty($this->config[$key])) {
                throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Paygate', ':missing' => $key], 4001);
            }
        }
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Accept cryptocurrency payments via Paygate (paygate.love). Get your API key and secret in the Paygate cabinet: Store -> Settings.',
            'form' => [
                'api_key' => [
                    'text',
                    [
                        'label' => 'API key (X-Api-Key)',
                    ],
                ],
                'api_secret' => [
                    'password',
                    [
                        'label' => 'API secret (webhook HMAC secret)',
                    ],
                ],
                'base_url' => [
                    'text',
                    [
                        'label' => 'Paygate base URL',
                        'description' => 'Leave default unless instructed otherwise.',
                        'required' => false,
                    ],
                ],
            ],
        ];
    }

    /**
     * Create a Paygate checkout and redirect the customer to it.
     */
    public function getHtml($api_admin, $invoice_id, $subscription): string
    {
        $invoiceModel = $this->di['db']->load('Invoice', $invoice_id);
        $invoiceService = $this->di['mod_service']('Invoice');
        $invoice = $invoiceService->toApiArray($invoiceModel, true);

        $amount = number_format((float) $invoiceService->getTotalWithTax($invoiceModel), 2, '.', '');

        // Ensure the webhook can be matched back to this invoice even
        // when the transaction record has no invoice_id yet.
        $callbackUrl = (string) ($this->config['notify_url'] ?? '');
        if ($callbackUrl !== '' && !str_contains($callbackUrl, 'invoice_id=')) {
            $callbackUrl .= (str_contains($callbackUrl, '?') ? '&' : '?') . 'invoice_id=' . $invoice_id;
        }

        $payload = [
            'amount' => $amount,
            'quote_currency' => (string) $invoice['currency'],
            'order_id' => (string) $invoice_id,
            'callback_url' => $callbackUrl,
            'success_url' => (string) ($this->config['thankyou_url'] ?? $this->config['return_url'] ?? ''),
        ];

        $response = $this->apiRequest('/v1/checkouts', $payload);

        if (empty($response['checkout_url']) || !is_string($response['checkout_url'])) {
            throw new Payment_Exception('Paygate did not return a checkout URL. Please try again or contact support.');
        }

        $url = htmlspecialchars($response['checkout_url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<p>' . __trans('Redirecting to the payment page...') . '</p>' . PHP_EOL
            . '<a class="btn btn-primary" href="' . $url . '" id="paygate-pay-link">' . __trans('Pay with crypto') . '</a>' . PHP_EOL
            . "<script>document.addEventListener('DOMContentLoaded', function () { window.location.href = " . json_encode($response['checkout_url']) . '; });</script>';
    }

    /**
     * Process a Paygate webhook. The webhook is the source of truth.
     */
    public function processTransaction($api_admin, $id, $data, $gateway_id): void
    {
        $rawBody = (string) ($data['http_raw_post_data'] ?? '');
        $signature = (string) ($data['server']['HTTP_X_SIGNATURE'] ?? ($_SERVER['HTTP_X_SIGNATURE'] ?? ''));

        $expected = hash_hmac('sha256', $rawBody, (string) $this->config['api_secret']);
        if ($signature === '' || !hash_equals($expected, strtolower(trim($signature)))) {
            http_response_code(401);

            throw new Payment_Exception('Paygate webhook signature is invalid');
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !isset($payload['invoice']) || !is_array($payload['invoice'])) {
            throw new Payment_Exception('Paygate webhook payload is malformed');
        }

        $pgInvoice = $payload['invoice'];
        $pgInvoiceId = (string) ($pgInvoice['id'] ?? '');
        $status = strtolower((string) ($pgInvoice['status'] ?? ''));
        $orderId = (string) ($pgInvoice['order_id'] ?? '');

        $tx = $api_admin->invoice_transaction_get(['id' => $id]);

        // Link the transaction to the FOSSBilling invoice.
        $invoiceId = null;
        if (!empty($tx['invoice_id'])) {
            $invoiceId = (int) $tx['invoice_id'];
        } elseif ($orderId !== '' && ctype_digit($orderId)) {
            $invoiceId = (int) $orderId;
        } elseif (!empty($data['get']['invoice_id'])) {
            $invoiceId = (int) $data['get']['invoice_id'];
        }

        if ($invoiceId === null || $invoiceId <= 0) {
            throw new Payment_Exception('Paygate webhook could not be matched to an invoice');
        }

        $updates = ['id' => $id, 'invoice_id' => $invoiceId, 'txn_status' => $status, 'type' => 'payment'];
        if ($pgInvoiceId !== '') {
            $updates['txn_id'] = $pgInvoiceId;
        }
        $api_admin->invoice_transaction_update($updates);

        $invoiceModel = $this->di['db']->load('Invoice', $invoiceId);
        if (!$invoiceModel instanceof Model_Invoice) {
            throw new Payment_Exception('Paygate webhook references an unknown invoice');
        }
        $invoiceService = $this->di['mod_service']('Invoice');

        switch ($status) {
            case 'paid':
            case 'overpaid':
            case 'settled':
                // Idempotency: never pay the same invoice twice.
                if ($invoiceModel->status === Model_Invoice::STATUS_PAID) {
                    break;
                }

                // Guard against concurrent webhook deliveries: re-read the
                // transaction and skip if a twin request already processed it.
                $fresh = $api_admin->invoice_transaction_get(['id' => $id]);
                if (is_array($fresh) && ($fresh['status'] ?? '') === Model_Transaction::STATUS_PROCESSED) {
                    return;
                }

                if (!$invoiceService->isInvoiceTypeDeposit($invoiceModel)) {
                    // Regular invoice: credit the client, then settle with credits.
                    $amount = $invoiceService->getTotalWithTax($invoiceModel);
                    $clientId = (int) $invoiceModel->client_id;

                    $api_admin->client_balance_add_funds([
                        'id' => $clientId,
                        'amount' => $amount,
                        'description' => 'Paygate transaction ' . ($pgInvoiceId !== '' ? $pgInvoiceId : $id),
                        'type' => 'Paygate',
                        'rel_id' => $pgInvoiceId !== '' ? $pgInvoiceId : (string) $id,
                    ]);

                    if (!$invoiceModel->approved) {
                        $invoiceService->approveInvoice($invoiceModel, ['use_credits' => false]);
                    }
                    $api_admin->invoice_pay_with_credits(['id' => $invoiceId]);
                } else {
                    // Deposit invoice: markAsPaid executes the deposit item,
                    // which itself adds the funds — crediting here too would
                    // double the client's balance.
                    $invoiceService->markAsPaid($invoiceModel);
                }

                $api_admin->invoice_transaction_update([
                    'id' => $id,
                    'status' => Model_Transaction::STATUS_PROCESSED,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

                break;

            case 'underpaid':
                // Do NOT pay the invoice; flag for manual review.
                $api_admin->invoice_transaction_update([
                    'id' => $id,
                    'status' => Model_Transaction::STATUS_RECEIVED,
                    'error' => sprintf('Paygate invoice %s is underpaid — manual review required', $pgInvoiceId),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

                return;

            case 'expired':
            case 'cancelled':
            case 'canceled':
                // Nothing to pay; just record the final gateway status.
                break;

            default:
                // Intermediate/unknown statuses (pending, detected, ...) — record and wait.
                $api_admin->invoice_transaction_update([
                    'id' => $id,
                    'status' => Model_Transaction::STATUS_RECEIVED,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

                return;
        }

        $api_admin->invoice_transaction_update([
            'id' => $id,
            'error' => '',
            'error_code' => null,
            'status' => Model_Transaction::STATUS_PROCESSED,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * POST JSON to the Paygate API.
     *
     * @return array<string, mixed>
     */
    private function apiRequest(string $path, array $payload): array
    {
        $base = rtrim((string) ($this->config['base_url'] ?? '') ?: 'https://paygate.love', '/');
        $url = $base . $path;

        $ch = curl_init($url);
        if ($ch === false) {
            throw new Payment_Exception('Unable to initialize HTTP client');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => [
                'X-Api-Key: ' . $this->config['api_key'],
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            throw new Payment_Exception('Paygate API connection failed: ' . $error);
        }

        $decoded = json_decode((string) $body, true);
        if ($httpCode < 200 || $httpCode >= 300) {
            $message = is_array($decoded) && isset($decoded['error']) ? (string) $decoded['error'] : ('HTTP ' . $httpCode);

            throw new Payment_Exception('Paygate API error: ' . $message);
        }

        if (!is_array($decoded)) {
            throw new Payment_Exception('Paygate API returned an invalid response');
        }

        return $decoded;
    }
}
