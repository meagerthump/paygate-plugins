<?php
/**
 * ipn_paygate.php — Paygate webhook endpoint for Zen Cart (catalog root),
 * modelled on Zen Cart's own ipn_main_handler.php bootstrap.
 *
 * Paygate POSTs the raw JSON invoice payload here with header
 *   X-Signature: HMAC-SHA256(raw_body, api_secret)
 * Body: { "invoice": { "order_id": "...", "id": "...", "status": "..." } }
 *
 * Status mapping:
 *   paid | overpaid | settled -> Paid status (default Processing)
 *   underpaid                 -> Hold status + comment (manual review)
 *   expired | cancelled       -> Cancelled status (only if not already paid)
 */

// Read the body and verify the signature BEFORE booting the full app framework.
$paygate_raw = file_get_contents('php://input');
$paygate_sig = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';

if ($paygate_raw === '' || $paygate_sig === '' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(401);
    exit('unauthorized');
}

// Boot Zen Cart (gives us $db, configuration constants incl. the API secret).
$loaderPrefix = 'paygate_ipn';
$show_all_errors = false;
require 'includes/application_top.php';

$paygate_secret = defined('MODULE_PAYMENT_PAYGATE_API_SECRET') ? trim(MODULE_PAYMENT_PAYGATE_API_SECRET) : '';
if ($paygate_secret === '' || !hash_equals(hash_hmac('sha256', $paygate_raw, $paygate_secret), $paygate_sig)) {
    http_response_code(401);
    paygate_ipn_exit('invalid signature');
}

$payload = json_decode($paygate_raw, true);
$invoice = (is_array($payload) && isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : null;
if (!$invoice || empty($invoice['order_id'])) {
    http_response_code(200);
    paygate_ipn_exit('ignored');
}

$order_id = (int)$invoice['order_id'];
$status = isset($invoice['status']) ? (string)$invoice['status'] : '';
$invoice_id = isset($invoice['id']) ? preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$invoice['id']) : '';

$check = $db->Execute("SELECT orders_id, orders_status FROM " . TABLE_ORDERS . " WHERE orders_id = " . (int)$order_id);
if ($check->EOF) {
    http_response_code(200);
    paygate_ipn_exit('order not found');
}
$current_status = (int)$check->fields['orders_status'];

$paid_status = defined('MODULE_PAYMENT_PAYGATE_PAID_STATUS_ID') ? (int)MODULE_PAYMENT_PAYGATE_PAID_STATUS_ID : 2;
$hold_status = defined('MODULE_PAYMENT_PAYGATE_HOLD_STATUS_ID') ? (int)MODULE_PAYMENT_PAYGATE_HOLD_STATUS_ID : 1;
$cancel_status = defined('MODULE_PAYMENT_PAYGATE_CANCEL_STATUS_ID') ? (int)MODULE_PAYMENT_PAYGATE_CANCEL_STATUS_ID : 1;

// Never-downgrade guard: has this order EVER been at the paid status?
// (The current status alone is not enough — an admin may have moved a paid
// order on to Shipped etc., and a late expired/cancelled webhook must not
// cancel it.)
$paid_history = $db->Execute("SELECT 1 FROM " . TABLE_ORDERS_STATUS_HISTORY . " WHERE orders_id = " . (int)$order_id . " AND orders_status_id = " . (int)$paid_status . " LIMIT 1");
$already_paid = !$paid_history->EOF;

// The status new orders are created with by paygate::before_process().
$pending_status = defined('MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID') ? (int)MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID : 1;

if (in_array($status, array('paid', 'overpaid', 'settled'), true)) {
    if (!$already_paid && $current_status !== $paid_status) {
        // Duplicate-delivery check: skip if this invoice was already recorded as paid.
        $dup = $db->Execute("SELECT orders_status_history_id FROM " . TABLE_ORDERS_STATUS_HISTORY . " WHERE orders_id = " . (int)$order_id . " AND comments LIKE 'Paygate: payment confirmed%" . zen_db_input($invoice_id) . "%' LIMIT 1");
        if ($dup->EOF) {
            paygate_ipn_set_status($order_id, $paid_status, 'Paygate: payment confirmed (' . $status . '), invoice ' . $invoice_id . '.', 1);
        }
    }
} elseif ($status === 'underpaid') {
    if (!$already_paid && $current_status !== $paid_status) {
        paygate_ipn_set_status($order_id, $hold_status, 'Paygate: invoice ' . $invoice_id . ' UNDERPAID — manual review required.', 0);
    }
} elseif (in_array($status, array('expired', 'cancelled', 'canceled'), true)) {
    // Only cancel an order that was never paid AND is still sitting in the
    // initial pending status — never downgrade a progressed order.
    if (!$already_paid && $current_status === $pending_status) {
        paygate_ipn_set_status($order_id, $cancel_status, 'Paygate: invoice ' . $invoice_id . ' ' . $status . ' without full payment.', 0);
    }
}

http_response_code(200);
paygate_ipn_exit('ok');

/** Update the order status + append an order_status_history row. */
function paygate_ipn_set_status($order_id, $status_id, $comment, $notify)
{
    global $db;
    if ($status_id > 0) {
        $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status = " . (int)$status_id . ", last_modified = now() WHERE orders_id = " . (int)$order_id);
    }
    zen_db_perform(TABLE_ORDERS_STATUS_HISTORY, array(
        'orders_id' => (int)$order_id,
        'orders_status_id' => (int)$status_id,
        'date_added' => 'now()',
        'customer_notified' => (int)$notify,
        'comments' => $comment,
    ));
}

/** End the request via application_bottom so sessions close cleanly. */
function paygate_ipn_exit($message)
{
    echo $message;
    if (file_exists('includes/application_bottom.php')) {
        require 'includes/application_bottom.php';
    }
    exit;
}
