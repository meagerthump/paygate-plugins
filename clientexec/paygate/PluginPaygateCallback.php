<?php
/**
 * Paygate — Crypto Payments: webhook (callback) handler for ClientExec.
 *
 * Verifies X-Signature = hex(hmac_sha256(rawBody, API Secret)) BEFORE acting.
 * Success statuses: paid | overpaid | settled -> record payment.
 * underpaid -> log for manual review (no payment recorded).
 * expired | cancelled | canceled -> log only; a paid invoice is never
 * downgraded because we only ever add payments on success statuses.
 */

require_once 'modules/admin/models/PluginCallback.php';
require_once 'modules/billing/models/class.gateway.plugin.php';

class PluginPaygateCallback extends PluginCallback
{
    public function processCallback()
    {
        $secret = trim((string) $this->settings->get('plugin_paygate_API Secret'));
        $rawBody = file_get_contents('php://input');
        $signature = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';

        if ($secret == '' || $signature == '' || $rawBody == '') {
            CE_Lib::log(4, 'Paygate callback: missing secret, signature or body');
            http_response_code(401);
            die('invalid');
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);
        if (!hash_equals($expected, $signature)) {
            CE_Lib::log(4, 'Paygate callback: bad signature');
            http_response_code(401);
            die('invalid signature');
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            http_response_code(400);
            die('bad payload');
        }

        // Payload carries both flat fields and a nested invoice{} — prefer nested.
        $inv = (isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : $payload;

        $orderId = isset($inv['order_id']) ? (string) $inv['order_id'] : '';
        if ($orderId == '') {
            http_response_code(200);
            die('ignored');
        }

        // order_id was set as "<host>:<invoiceNumber>" — recover the CE invoice id.
        $parts = explode(':', $orderId);
        $invoiceId = (int) end($parts);
        if ($invoiceId <= 0) {
            http_response_code(200);
            die('ignored');
        }

        $status = isset($inv['status']) ? strtolower((string) $inv['status']) : '';
        $transId = isset($inv['invoice_id']) ? (string) $inv['invoice_id']
            : (isset($inv['id']) ? (string) $inv['id'] : $orderId);

        if ($status == 'underpaid') {
            // Needs a human decision — leave a trace, do not record payment.
            CE_Lib::log(4, 'Paygate callback: invoice ' . $invoiceId . ' UNDERPAID (paygate tx ' . $transId . ') — manual review required');
            http_response_code(200);
            die('underpaid-noted');
        }

        if (!in_array($status, array('paid', 'overpaid', 'settled'), true)) {
            // expired / cancelled / pending / detected etc.: acknowledge only.
            // We never recorded a payment for these, so nothing to downgrade.
            CE_Lib::log(3, 'Paygate callback: invoice ' . $invoiceId . ' status "' . $status . '" — no action');
            http_response_code(200);
            die('ok');
        }

        $amount = (isset($inv['amount_received']) && $inv['amount_received'] !== '')
            ? $inv['amount_received']
            : (isset($inv['amount_expected']) ? $inv['amount_expected'] : '');

        // A success webhook with no positive amount is malformed — reject so Paygate retries.
        if ($amount === '' || !is_numeric($amount) || (float) $amount <= 0) {
            CE_Lib::log(4, 'Paygate callback: success status without amount for invoice ' . $invoiceId);
            http_response_code(400);
            die('missing amount');
        }

        $cPlugin = new Plugin($invoiceId, 'paygate', $this->user);
        $cPlugin->setTransactionID($transId);
        $cPlugin->setAmount($amount);
        $cPlugin->setAction('charge');
        $cPlugin->PaymentAccepted(
            $amount,
            'Paygate crypto payment accepted (status: ' . $status . ', tx: ' . $transId . ').',
            $transId
        );

        http_response_code(200);
        echo 'ok';
    }
}
