<?php
/*
  Paygate — signed webhook handler for osCommerce Online Merchant v2.3.x

  Structure mirrors ext/modules/payment/paypal/standard_ipn.php from the
  stock 2.3.4 distribution: bootstrap application_top.php, load the payment
  module, process the notification, exit.

  Security: the raw request body is authenticated with
  hash_equals(hash_hmac('sha256', $raw, API_SECRET), X-Signature).
  Anything that fails verification is answered with 401 and ignored.

  Released under the GNU General Public License
*/

  chdir('../../../../');
  require('includes/application_top.php');

  if (!defined('MODULE_PAYMENT_PAYGATE_STATUS') || (MODULE_PAYMENT_PAYGATE_STATUS != 'True')) {
    paygate_respond('HTTP/1.1 404 Not Found', 'module disabled');
  }

  $raw = file_get_contents('php://input');
  $signature = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';
  $secret = defined('MODULE_PAYMENT_PAYGATE_API_SECRET') ? trim(MODULE_PAYMENT_PAYGATE_API_SECRET) : '';

  if (($raw == '') || ($signature == '') || ($secret == '')) {
    paygate_respond('HTTP/1.1 401 Unauthorized', 'unauthorized');
  }

  $expected = hash_hmac('sha256', $raw, $secret);

  if (!hash_equals($expected, $signature)) {
    paygate_respond('HTTP/1.1 401 Unauthorized', 'invalid signature');
  }

  $payload = json_decode($raw, true);
  $invoice = (isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : null;

  if (($invoice === null) || !isset($invoice['order_id']) || ((string)$invoice['order_id'] == '')) {
    paygate_respond('HTTP/1.1 200 OK', 'ignored');
  }

  $ref = (string)$invoice['order_id'];
  $status = isset($invoice['status']) ? (string)$invoice['status'] : '';
  $invoice_id = isset($invoice['id']) ? preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$invoice['id']) : '';

  // Locate the osCommerce order by the reference stamped into
  // orders_status_history by paygate::after_process().
  $orders_id = 0;
  $find_query = tep_db_query("select orders_id from " . TABLE_ORDERS_STATUS_HISTORY . " where comments like '%[ref " . tep_db_input($ref) . "]%' order by orders_status_history_id desc limit 1");
  if (tep_db_num_rows($find_query) > 0) {
    $find = tep_db_fetch_array($find_query);
    $orders_id = (int)$find['orders_id'];
  }

  if ($orders_id < 1) {
    // Order not created yet (customer has not returned to the store) or
    // unknown reference. If this is a verified payment, persist the event so
    // the merchant can reconcile it manually, then answer non-2xx so Paygate
    // retries the webhook for a while.
    if (in_array($status, array('paid', 'overpaid', 'settled'))) {
      paygate_record_pending_payment($ref, $invoice_id, $invoice, $raw);
    }
    paygate_respond('HTTP/1.1 409 Conflict', 'order not found yet');
  }

  // Duplicate-delivery guard: if this invoice id was already recorded as a
  // final result, acknowledge and exit.
  if ($invoice_id != '') {
    $dup_query = tep_db_query("select orders_status_history_id from " . TABLE_ORDERS_STATUS_HISTORY . " where orders_id = '" . (int)$orders_id . "' and comments like '%[invoice " . tep_db_input($invoice_id) . "]%' limit 1");
    if (tep_db_num_rows($dup_query) > 0) {
      paygate_respond('HTTP/1.1 200 OK', 'duplicate');
    }
  }

  $order_query = tep_db_query("select orders_status from " . TABLE_ORDERS . " where orders_id = '" . (int)$orders_id . "'");
  if (tep_db_num_rows($order_query) < 1) {
    paygate_respond('HTTP/1.1 409 Conflict', 'order missing');
  }
  $order_row = tep_db_fetch_array($order_query);
  $current_status = (int)$order_row['orders_status'];

  $paid_status_id = (defined('MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID') && ((int)MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID > 0)) ? (int)MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID : 2;
  // Never-downgrade guard: treat the order as paid if it is at the paid
  // status now OR was ever moved through it (an admin may have progressed a
  // paid order to Delivered etc. before a late expired/cancelled webhook).
  $already_paid = ($current_status == $paid_status_id);
  if (!$already_paid) {
    $paid_history_query = tep_db_query("select orders_status_history_id from " . TABLE_ORDERS_STATUS_HISTORY . " where orders_id = '" . (int)$orders_id . "' and orders_status_id = '" . (int)$paid_status_id . "' limit 1");
    $already_paid = (tep_db_num_rows($paid_history_query) > 0);
  }

  if (in_array($status, array('paid', 'overpaid', 'settled'))) {
    paygate_set_status($orders_id, $paid_status_id, 'Paygate: payment ' . $status . ' [invoice ' . $invoice_id . ']', true);
    paygate_respond('HTTP/1.1 200 OK', 'ok');
  } elseif ($status == 'underpaid') {
    if (!$already_paid) {
      // Stock 2.3.x has no "On Hold" status by default; use it if the store
      // has one, otherwise keep the current status and record the problem.
      $hold_status_id = paygate_find_status_id('On Hold');
      $target = ($hold_status_id > 0) ? $hold_status_id : $current_status;
      paygate_set_status($orders_id, $target, 'Paygate: payment UNDERPAID — manual review required [invoice ' . $invoice_id . ']', false);
    }
    paygate_respond('HTTP/1.1 200 OK', 'ok');
  } elseif (in_array($status, array('expired', 'cancelled', 'canceled'))) {
    if (!$already_paid) {
      $cancel_status_id = paygate_find_status_id('Cancelled');
      $target = ($cancel_status_id > 0) ? $cancel_status_id : $current_status;
      paygate_set_status($orders_id, $target, 'Paygate: invoice ' . $status . ' [invoice ' . $invoice_id . ']', false);
    }
    paygate_respond('HTTP/1.1 200 OK', 'ok');
  }

  paygate_respond('HTTP/1.1 200 OK', 'ignored status');

// -- helpers -------------------------------------------------------------

  function paygate_set_status($orders_id, $status_id, $comment, $notify) {
    tep_db_query("update " . TABLE_ORDERS . " set orders_status = '" . (int)$status_id . "', last_modified = now() where orders_id = '" . (int)$orders_id . "'");

    $sql_data_array = array('orders_id' => (int)$orders_id,
                            'orders_status_id' => (int)$status_id,
                            'date_added' => 'now()',
                            'customer_notified' => ($notify && (SEND_EMAILS == 'true')) ? '1' : '0',
                            'comments' => $comment);

    tep_db_perform(TABLE_ORDERS_STATUS_HISTORY, $sql_data_array);
  }

  function paygate_record_pending_payment($ref, $invoice_id, $invoice, $raw) {
    tep_db_query("create table if not exists paygate_pending_payments (
                    id int not null auto_increment,
                    ref varchar(64) not null,
                    invoice_id varchar(64) not null,
                    amount varchar(32) not null default '',
                    currency varchar(16) not null default '',
                    raw_payload text,
                    created_at datetime not null,
                    primary key (id),
                    key idx_invoice (invoice_id)
                  )");

    // One row per invoice: skip if this event was already recorded.
    $exists_query = tep_db_query("select id from paygate_pending_payments where invoice_id = '" . tep_db_input($invoice_id) . "' limit 1");
    if (tep_db_num_rows($exists_query) > 0) {
      return;
    }

    $amount = isset($invoice['amount_received']) ? (string)$invoice['amount_received'] : (isset($invoice['amount']) ? (string)$invoice['amount'] : '');
    $currency = isset($invoice['quote_currency']) ? (string)$invoice['quote_currency'] : '';

    tep_db_query("insert into paygate_pending_payments (ref, invoice_id, amount, currency, raw_payload, created_at) values ('" . tep_db_input($ref) . "', '" . tep_db_input($invoice_id) . "', '" . tep_db_input($amount) . "', '" . tep_db_input($currency) . "', '" . tep_db_input($raw) . "', now())");
  }

  function paygate_find_status_id($name) {
    global $languages_id;

    $query = tep_db_query("select orders_status_id from " . TABLE_ORDERS_STATUS . " where orders_status_name = '" . tep_db_input($name) . "' and language_id = '" . (int)$languages_id . "' limit 1");

    if (tep_db_num_rows($query) > 0) {
      $row = tep_db_fetch_array($query);
      return (int)$row['orders_status_id'];
    }

    return 0;
  }

  function paygate_respond($header, $message) {
    header($header);
    header('Content-Type: text/plain');
    echo $message;

    if (function_exists('tep_session_destroy')) {
      tep_session_destroy();
    }

    require('includes/application_bottom.php');
    exit;
  }
?>
