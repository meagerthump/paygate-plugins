<?php

namespace Paymenter\Extensions\Gateways\Paygate;

use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Paygate crypto payment gateway for Paymenter.
 *
 * Creates a hosted checkout via POST {base_url}/v1/checkouts and marks the
 * invoice paid from a HMAC-signed webhook.
 */
class Paygate extends Gateway
{
    public function boot()
    {
        require __DIR__ . '/routes.php';
    }

    /**
     * Get all the configuration for the extension
     *
     * @param  array  $values
     * @return array
     */
    public function getConfig($values = [])
    {
        return [
            [
                'name' => 'api_key',
                'label' => 'API Key',
                'type' => 'text',
                'required' => true,
                'description' => 'Paygate API key (merchant dashboard -> API).',
            ],
            [
                'name' => 'api_secret',
                'label' => 'API Secret',
                'type' => 'text',
                'required' => true,
                'description' => 'Used to verify webhook signatures (HMAC-SHA256).',
            ],
            [
                'name' => 'base_url',
                'label' => 'Base URL',
                'type' => 'text',
                'required' => false,
                'default' => 'https://paygate.love',
                'description' => 'Paygate API base URL. Leave default unless self-hosting.',
            ],
        ];
    }

    private function baseUrl(): string
    {
        $base = trim((string) ($this->config('base_url') ?: 'https://paygate.love'));

        return rtrim($base, '/');
    }

    /**
     * Create a Paygate checkout and return its URL for redirect.
     *
     * @param  mixed  $total
     * @return string
     */
    public function pay(Invoice $invoice, $total)
    {
        $response = Http::timeout(30)->connectTimeout(10)->withHeaders([
            'X-Api-Key' => $this->config('api_key'),
            'Content-Type' => 'application/json',
        ])->post($this->baseUrl() . '/v1/checkouts', [
            'amount' => number_format((float) $total, 2, '.', ''),
            'quote_currency' => $invoice->currency_code,
            'order_id' => (string) $invoice->id,
            'callback_url' => route('extensions.gateways.paygate.webhook'),
            'success_url' => route('invoices.show', $invoice) . '?checkPayment=true',
        ]);

        if (!$response->successful() || empty($response->json()['checkout_url'])) {
            throw new Exception('Paygate API error: ' . $response->body());
        }

        return $response->json()['checkout_url'];
    }

    /**
     * Handle Paygate webhook (raw JSON body, X-Signature = hex HMAC-SHA256 of body).
     */
    public function webhook(Request $request)
    {
        $rawBody = $request->getContent();
        $signature = (string) $request->header('X-Signature', '');
        $secret = (string) $this->config('api_secret');

        $expected = hash_hmac('sha256', $rawBody, $secret);
        if ($secret === '' || $signature === '' || !hash_equals($expected, $signature)) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $payload = json_decode($rawBody, true);
        $data = $payload['invoice'] ?? null;
        if (!is_array($data) || empty($data['id']) || !isset($data['order_id'], $data['status'])) {
            return response()->json(['error' => 'Malformed payload'], 400);
        }

        $invoice = Invoice::find($data['order_id']);
        if (!$invoice) {
            return response()->json(['error' => 'Unknown invoice'], 404);
        }

        $status = strtolower((string) $data['status']);

        if (in_array($status, ['paid', 'overpaid', 'settled'], true)) {
            // Idempotency: skip if this Paygate invoice was already recorded
            // (addPayment also upserts by transaction_id as a second guard).
            $alreadyRecorded = $invoice->transactions()
                ->where('transaction_id', $data['id'])
                ->exists();

            if (!$alreadyRecorded && $invoice->remaining > 0) {
                ExtensionHelper::addPayment($invoice->id, 'Paygate', $invoice->remaining, transactionId: $data['id']);
            }
        } elseif ($status === 'underpaid') {
            Log::warning('Paygate: invoice underpaid, manual review required', [
                'paymenter_invoice_id' => $invoice->id,
                'paygate_invoice_id' => $data['id'],
            ]);
        }
        // expired / cancelled: intentionally no action.

        return response()->json(['success' => true]);
    }
}
