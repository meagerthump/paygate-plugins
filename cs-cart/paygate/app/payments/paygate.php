<?php
/**
 * Paygate payment processor for CS-Cart 4.x.
 *
 * One file handles both directions (the CS-Cart convention):
 *   • checkout redirect — create a Paygate checkout and send the customer to it
 *   • PAYMENT_NOTIFICATION — verify the HMAC webhook and set the order status
 *
 * Thin adapter over Paygate's HTTP API; no funds or keys beyond the merchant's own.
 */

use Tygh\Registry;

if (!defined('BOOTSTRAP')) {
    die('Access denied');
}

if (defined('PAYMENT_NOTIFICATION')) {
    // ── Webhook (source of truth) ────────────────────────────────────────────
    $raw = file_get_contents('php://input');
    $sig = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';
    $payload = json_decode($raw, true);
    $invoice = (is_array($payload) && isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : null;

    $out_order_id = ($invoice && !empty($invoice['order_id'])) ? (int) $invoice['order_id'] : 0;
    $order_info = $out_order_id ? fn_get_order_info($out_order_id) : array();

    $secret = '';
    if (!empty($order_info['payment_method']['processor_params']['api_secret'])) {
        $secret = trim((string) $order_info['payment_method']['processor_params']['api_secret']);
    }

    $ok = false;
    if ($secret !== '' && $sig !== '' && $raw !== '') {
        $ok = hash_equals(hash_hmac('sha256', $raw, $secret), $sig);
    }

    if (!$ok || !$order_info) {
        header('HTTP/1.1 401 Unauthorized');
        die('invalid');
    }

    $status = isset($invoice['status']) ? (string) $invoice['status'] : '';
    $current = isset($order_info['status']) ? (string) $order_info['status'] : '';
    $success = array('paid', 'overpaid', 'settled');
    // Never downgrade: Processed and Complete are both terminal-paid states.
    $paid_like = in_array($current, array('P', 'C'), true);

    if (in_array($status, $success, true)) {
        if (!$paid_like) { // idempotent: only accept once
            fn_change_order_status($out_order_id, 'P');
        }
    } elseif ($status === 'underpaid') {
        if (!$paid_like) {
            fn_change_order_status($out_order_id, 'I'); // Incomplete — manual review
        }
    } elseif (in_array($status, array('expired', 'cancelled', 'canceled'), true)) {
        // Only fail orders still awaiting payment (Open/Incomplete).
        if (!$paid_like && in_array($current, array('O', 'I'), true)) {
            fn_change_order_status($out_order_id, 'F'); // Failed
        }
    }

    header('HTTP/1.1 200 OK');
    die('ok');
} else {
    // ── Checkout redirect ────────────────────────────────────────────────────
    $params = isset($processor_data['processor_params']) ? $processor_data['processor_params'] : array();
    $api_key = isset($params['api_key']) ? trim((string) $params['api_key']) : '';
    $base = isset($params['base_url']) ? rtrim(trim((string) $params['base_url']), '/') : '';
    if ($base === '') {
        $base = 'https://paygate.love';
    }

    $checkout_url = '';
    if ($api_key !== '') {
        $body = json_encode(array(
            'amount' => number_format((float) $order_info['total'], 2, '.', ''),
            'quote_currency' => CART_PRIMARY_CURRENCY, // order totals are stored in the primary currency
            'order_id' => (string) $order_id,
            'callback_url' => Registry::get('config.current_location') . '/index.php?dispatch=payment_notification.notify&payment=paygate',
            'success_url' => fn_url("checkout.complete?order_id={$order_id}", 'C'),
        ));

        $ch = curl_init($base . '/v1/checkouts');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'X-Api-Key: ' . $api_key,
            'Content-Type: application/json',
            'Accept: application/json',
        ));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response !== false && $code >= 200 && $code < 300) {
            $data = json_decode($response, true);
            if (is_array($data) && !empty($data['checkout_url'])) {
                $checkout_url = (string) $data['checkout_url'];
            }
        }
    }

    if ($checkout_url !== '') {
        header('Location: ' . $checkout_url);
        exit;
    }

    // Failed to start — mark the order failed and return the customer to it.
    fn_change_order_status($order_id, 'F');
    fn_redirect("checkout.checkout");
    exit;
}
