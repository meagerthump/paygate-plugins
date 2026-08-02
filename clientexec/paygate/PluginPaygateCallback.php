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
        if (!hash_equals($expected, strtolower($signature))) {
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

        // Cross-install replay guard: several installs may share one Paygate
        // account (same api_secret). A validly-signed webhook for install A
        // must not credit invoice N on install B — require the host prefix in
        // order_id to match THIS install's host.
        if (count($parts) >= 2) {
            $expectedHost = preg_replace('/[^a-z0-9.\-]/i', '', (string) parse_url(
                (isset($_SERVER['HTTP_HOST']) ? '//' . $_SERVER['HTTP_HOST'] : '//clientexec'),
                PHP_URL_HOST
            ));
            $gotHost = strtolower((string) $parts[0]);
            if ($expectedHost !== '' && $gotHost !== strtolower($expectedHost)) {
                CE_Lib::log(4, 'Paygate callback: order_id host "' . $gotHost . '" does not match this install ("' . $expectedHost . '") — ignored');
                http_response_code(200);
                die('foreign-install');
            }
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
            : (isset($inv['amount_expected']) && $inv['amount_expected'] !== '' ? $inv['amount_expected']
                : (isset($payload['amount_received']) && $payload['amount_received'] !== '' ? $payload['amount_received']
                    : (isset($payload['amount_expected']) ? $payload['amount_expected'] : '')));

        // A success webhook with no positive amount is malformed — reject so Paygate retries.
        if ($amount === '' || !is_numeric($amount) || (float) $amount <= 0) {
            CE_Lib::log(4, 'Paygate callback: success status without amount for invoice ' . $invoiceId);
            http_response_code(400);
            die('missing amount');
        }

        // Idempotency: CE core has no checkCbTransID equivalent, so serialize and
        // dedupe per Paygate transaction with a local marker (flock) — a replayed
        // success webhook must not record the payment twice.
        $lockPath = sys_get_temp_dir() . '/paygate_ce_' . sha1($transId) . '.lock';
        $lockFp = fopen($lockPath, 'c+');
        if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            http_response_code(200);
            die('in-progress');
        }
        if (trim((string) stream_get_contents($lockFp)) === 'done') {
            flock($lockFp, LOCK_UN);
            http_response_code(200);
            die('duplicate');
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

        // Persist the dedupe marker only after the payment is recorded.
        ftruncate($lockFp, 0);
        rewind($lockFp);
        fwrite($lockFp, 'done');
        fflush($lockFp);
        flock($lockFp, LOCK_UN);

        http_response_code(200);
        echo 'ok';
    }
}
