<?php

namespace Azuriom\Plugin\Shop\Payment\Method;

use Azuriom\Plugin\Shop\Cart\Cart;
use Azuriom\Plugin\Shop\Models\Payment;
use Azuriom\Plugin\Shop\Payment\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class PaygateMethod extends PaymentMethod
{
    /**
     * The payment method id name.
     *
     * @var string
     */
    protected $id = 'paygate';

    /**
     * The payment method display name.
     *
     * @var string
     */
    protected $name = 'Paygate';

    public function startPayment(Cart $cart, float $amount, string $currency)
    {
        $payment = $this->createPayment($cart, $amount, $currency);

        $response = Http::timeout(30)
            ->connectTimeout(10)
            ->withHeaders([
            'X-Api-Key' => $this->gateway->data['api_key'],
        ])->post($this->baseUrl().'/v1/checkouts', [
            'amount' => number_format($amount, 2, '.', ''),
            'quote_currency' => $currency,
            'order_id' => (string) $payment->id,
            'description' => $this->getPurchaseDescription($payment),
            'callback_url' => route('shop.payments.notification', ['gateway' => $this->id]),
            'success_url' => route('shop.payments.success', [
                'gateway' => $this->id,
                'id' => $payment->id,
            ]),
        ]);

        if (! $response->successful()) {
            logger()->error('[Shop] Paygate checkout creation failed: '.$response->body());

            return $this->errorResponse();
        }

        $checkoutUrl = $response->json('checkout_url');

        if ($checkoutUrl === null) {
            logger()->error('[Shop] Paygate checkout response missing checkout_url: '.$response->body());

            return $this->errorResponse();
        }

        if (($invoiceId = $response->json('id')) !== null) {
            $payment->update(['transaction_id' => $invoiceId]);
        }

        return redirect()->away($checkoutUrl);
    }

    public function notification(Request $request, ?string $paymentId)
    {
        $content = $request->getContent();
        $signature = $request->header('X-Signature');
        $apiSecret = (string) ($this->gateway->data['api_secret'] ?? '');

        if ($apiSecret === '') {
            return response()->json([
                'status' => false,
                'message' => 'Gateway is not configured',
            ], 401);
        }

        $expected = hash_hmac('sha256', $content, $apiSecret);

        if ($signature === null || ! hash_equals($expected, strtolower(trim($signature)))) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid signature',
            ], 401);
        }

        $invoice = $request->json('invoice');

        if (! is_array($invoice) || ! isset($invoice['id'], $invoice['order_id'], $invoice['status'])) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid payload',
            ], 400);
        }

        $payment = Payment::find($invoice['order_id']);

        if ($payment === null) {
            logger()->warning('[Shop] Paygate notification for unknown payment #'.$invoice['order_id']);

            return response()->json([
                'status' => false,
                'message' => 'Unable to retrieve the payment',
            ], 400);
        }

        switch ($invoice['status']) {
            case 'paid':
            case 'overpaid':
            case 'settled':
                if ($payment->gateway_type !== $this->id) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Payment does not belong to this gateway',
                    ], 400);
                }

                if ($payment->isCompleted()) {
                    return response()->json([
                        'status' => true,
                        'message' => 'Payment already completed',
                    ]);
                }

                if (! $payment->isPending()) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Payment is not pending',
                    ], 400);
                }

                $invoiceAmount = $invoice['amount_expected'] ?? $invoice['amount'] ?? null;

                if ($invoiceAmount === null
                    || number_format((float) $invoiceAmount, 2, '.', '') !== number_format((float) $payment->price, 2, '.', '')) {
                    logger()->warning("[Shop] Paygate invoice {$invoice['id']} amount mismatch for payment #{$payment->id}.");

                    return response()->json([
                        'status' => false,
                        'message' => 'Invoice amount does not match the payment amount',
                    ], 400);
                }

                // processPayment() is idempotent: already completed payments return a 200 without redelivery.
                return $this->processPayment($payment, $invoice['id']);
            case 'underpaid':
                logger()->warning("[Shop] Paygate invoice {$invoice['id']} for payment #{$payment->id} is underpaid, waiting for manual review.");

                $payment->update(['transaction_id' => $invoice['id']]);

                return response()->json([
                    'status' => true,
                    'message' => 'Underpaid invoice, payment kept pending',
                ]);
            case 'expired':
            case 'cancelled':
            case 'canceled':
                if ($payment->isCompleted()) {
                    return response()->json([
                        'status' => true,
                        'message' => 'Payment already completed',
                    ]);
                }

                return $this->invalidPayment($payment, $invoice['id'], 'Invoice '.$invoice['status']);
            default:
                return response()->json([
                    'status' => true,
                    'message' => 'Ignored invoice status: '.$invoice['status'],
                ]);
        }
    }

    public function view(): string
    {
        return 'shop::admin.gateways.methods.paygate';
    }

    public function rules(): array
    {
        return [
            'api_key' => ['required', 'string'],
            'api_secret' => ['required', 'string'],
            'base_url' => ['nullable', 'url'],
        ];
    }

    protected function baseUrl(): string
    {
        return rtrim($this->gateway->data['base_url'] ?? 'https://paygate.love', '/');
    }
}
