<?php
/*
  Paygate — crypto payments for osCommerce Online Merchant v2.3.x

  Pattern follows the stock osCommerce 2.3.4 payment modules:
  moneyorder.php (module skeleton) and paypal_standard.php (redirect +
  return-to-checkout_process flow with an out-of-band notification handler
  in ext/modules/payment/paygate/callback.php).

  Flow (honest paypal_standard-style "order created on return"):
   1. Customer clicks Confirm on checkout_confirmation -> checkout_process
      runs $payment_modules->before_process().
   2. First pass: before_process() POSTs {base}/v1/checkouts (X-Api-Key)
      and tep_redirect()s the customer to the hosted checkout_url. A unique
      reference (cartID + entropy) is sent as Paygate order_id and kept in
      the session. No osCommerce order exists yet.
   3. Paygate sends the customer back to success_url =
      checkout_process.php?paygate_return=1 — on this second pass
      before_process() returns and checkout_process creates the order.
   4. after_process() stamps the order history with the Paygate reference
      so the signed webhook (callback.php) can find the order and set its
      final status. The webhook is the source of truth for payment.

  Released under the GNU General Public License
*/

  class paygate {
    var $code, $title, $description, $enabled, $sort_order, $order_status;

    // PHP 5/7/8 constructor
    function __construct() {
      global $order;

      $this->code = 'paygate';
      $this->title = defined('MODULE_PAYMENT_PAYGATE_TEXT_TITLE') ? MODULE_PAYMENT_PAYGATE_TEXT_TITLE : 'Paygate';
      $this->public_title = defined('MODULE_PAYMENT_PAYGATE_TEXT_PUBLIC_TITLE') ? MODULE_PAYMENT_PAYGATE_TEXT_PUBLIC_TITLE : $this->title;
      $this->description = defined('MODULE_PAYMENT_PAYGATE_TEXT_DESCRIPTION') ? MODULE_PAYMENT_PAYGATE_TEXT_DESCRIPTION : '';
      $this->sort_order = defined('MODULE_PAYMENT_PAYGATE_SORT_ORDER') ? MODULE_PAYMENT_PAYGATE_SORT_ORDER : 0;
      $this->enabled = defined('MODULE_PAYMENT_PAYGATE_STATUS') && (MODULE_PAYMENT_PAYGATE_STATUS == 'True') ? true : false;
      $this->order_status = defined('MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID') && ((int)MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID > 0) ? (int)MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID : 0;

      if (!function_exists('curl_init')) {
        $this->description = '<div class="secWarning">Paygate requires the PHP cURL extension.</div>' . $this->description;
        $this->enabled = false;
      }

      if ($this->enabled === true) {
        if (!defined('MODULE_PAYMENT_PAYGATE_API_KEY') || (trim(MODULE_PAYMENT_PAYGATE_API_KEY) == '') || !defined('MODULE_PAYMENT_PAYGATE_API_SECRET') || (trim(MODULE_PAYMENT_PAYGATE_API_SECRET) == '')) {
          $this->description = '<div class="secWarning">Paygate is not fully configured (API Key and API Secret are required).</div>' . $this->description;
          $this->enabled = false;
        }
      }

      if (is_object($order)) $this->update_status();
    }

    // PHP4-style constructor kept as a BC alias for very old 2.3.x cores
    function paygate() {
      $this->__construct();
    }

    function update_status() {
      return false;
    }

    function javascript_validation() {
      return false;
    }

    function selection() {
      return array('id' => $this->code,
                   'module' => $this->public_title);
    }

    function pre_confirmation_check() {
      global $cartID, $cart;

      if (empty($cart->cartID)) {
        $cartID = $cart->cartID = $cart->generate_cart_id();
      }

      if (!tep_session_is_registered('cartID')) {
        tep_session_register('cartID');
      }

      return false;
    }

    function confirmation() {
      return array('title' => MODULE_PAYMENT_PAYGATE_TEXT_DESCRIPTION);
    }

    function process_button() {
      return false;
    }

    function before_process() {
      global $HTTP_GET_VARS, $order, $cartID, $paygate_checkout_id, $paygate_ref, $messageStack;

      $get_vars = isset($HTTP_GET_VARS) ? $HTTP_GET_VARS : $_GET;

      // Second pass: customer is back from the hosted checkout page.
      // Let checkout_process continue and create the order; the signed
      // webhook remains the source of truth for the payment itself.
      if (isset($get_vars['paygate_return']) && tep_session_is_registered('paygate_checkout_id')) {
        return false;
      }

      // First pass: create a checkout at Paygate and redirect the customer.
      $ref = (isset($cartID) ? $cartID : 'osc') . '-' . substr(md5(uniqid(mt_rand(), true)), 0, 12);

      $amount = number_format((float)$order->info['total'] * (float)$order->info['currency_value'], 2, '.', '');

      $params = array('amount' => $amount,
                      'quote_currency' => $order->info['currency'],
                      'order_id' => $ref,
                      'callback_url' => tep_href_link('ext/modules/payment/paygate/callback.php', '', 'SSL', false, false),
                      'success_url' => tep_href_link(FILENAME_CHECKOUT_PROCESS, 'paygate_return=1', 'SSL'));

      $response = $this->apiCall('/v1/checkouts', $params);

      if (!is_array($response) || !isset($response['checkout_url']) || (trim($response['checkout_url']) == '')) {
        if (is_object($messageStack)) {
          $messageStack->add_session('checkout_payment', MODULE_PAYMENT_PAYGATE_TEXT_ERROR_API);
        }
        tep_redirect(tep_href_link(FILENAME_CHECKOUT_PAYMENT, '', 'SSL'));
      }

      $paygate_ref = $ref;
      $paygate_checkout_id = isset($response['id']) ? (string)$response['id'] : $ref;

      if (!tep_session_is_registered('paygate_ref')) tep_session_register('paygate_ref');
      if (!tep_session_is_registered('paygate_checkout_id')) tep_session_register('paygate_checkout_id');

      tep_redirect($response['checkout_url']);

      return false; // not reached
    }

    function after_process() {
      global $insert_id, $paygate_checkout_id, $paygate_ref;

      // Stamp the freshly created order with the Paygate reference so the
      // webhook (callback.php) can locate it via orders_status_history.
      if (isset($insert_id) && ((int)$insert_id > 0) && tep_session_is_registered('paygate_ref')) {
        $sql_data_array = array('orders_id' => (int)$insert_id,
                                'orders_status_id' => ($this->order_status > 0) ? (int)$this->order_status : (int)DEFAULT_ORDERS_STATUS_ID,
                                'date_added' => 'now()',
                                'customer_notified' => '0',
                                'comments' => 'Paygate: awaiting confirmation [ref ' . $paygate_ref . '] [checkout ' . $paygate_checkout_id . ']');

        tep_db_perform(TABLE_ORDERS_STATUS_HISTORY, $sql_data_array);
      }

      if (tep_session_is_registered('paygate_ref')) tep_session_unregister('paygate_ref');
      if (tep_session_is_registered('paygate_checkout_id')) tep_session_unregister('paygate_checkout_id');

      return false;
    }

    function get_error() {
      return false;
    }

    function check() {
      if (!isset($this->_check)) {
        $check_query = tep_db_query("select configuration_value from " . TABLE_CONFIGURATION . " where configuration_key = 'MODULE_PAYMENT_PAYGATE_STATUS'");
        $this->_check = tep_db_num_rows($check_query);
      }
      return $this->_check;
    }

    function install() {
      tep_db_query("insert into " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, set_function, date_added) values ('Enable Paygate Module', 'MODULE_PAYMENT_PAYGATE_STATUS', 'True', 'Do you want to accept crypto payments via Paygate?', '6', '1', 'tep_cfg_select_option(array(\'True\', \'False\'), ', now())");
      tep_db_query("insert into " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) values ('API Key', 'MODULE_PAYMENT_PAYGATE_API_KEY', '', 'Your Paygate API key (sent as X-Api-Key).', '6', '2', now())");
      tep_db_query("insert into " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) values ('API Secret', 'MODULE_PAYMENT_PAYGATE_API_SECRET', '', 'Your Paygate API secret used to verify webhook HMAC signatures.', '6', '3', now())");
      tep_db_query("insert into " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) values ('Base URL', 'MODULE_PAYMENT_PAYGATE_BASE_URL', 'https://paygate.love', 'Paygate API base URL.', '6', '4', now())");
      tep_db_query("insert into " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) values ('Sort order of display.', 'MODULE_PAYMENT_PAYGATE_SORT_ORDER', '0', 'Sort order of display. Lowest is displayed first.', '6', '5', now())");
      tep_db_query("insert into " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, set_function, use_function, date_added) values ('Set Paid Order Status', 'MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID', '2', 'Set the status of orders confirmed paid by Paygate to this value (default: Processing).', '6', '6', 'tep_cfg_pull_down_order_statuses(', 'tep_get_order_status_name', now())");
    }

    function remove() {
      tep_db_query("delete from " . TABLE_CONFIGURATION . " where configuration_key in ('" . implode("', '", $this->keys()) . "')");
    }

    function keys() {
      return array('MODULE_PAYMENT_PAYGATE_STATUS', 'MODULE_PAYMENT_PAYGATE_API_KEY', 'MODULE_PAYMENT_PAYGATE_API_SECRET', 'MODULE_PAYMENT_PAYGATE_BASE_URL', 'MODULE_PAYMENT_PAYGATE_SORT_ORDER', 'MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID');
    }

    // -- helpers ---------------------------------------------------------

    function apiCall($path, $params) {
      $base = defined('MODULE_PAYMENT_PAYGATE_BASE_URL') ? rtrim(trim(MODULE_PAYMENT_PAYGATE_BASE_URL), '/') : '';
      if ($base == '') $base = 'https://paygate.love';

      $body = json_encode($params);

      $curl = curl_init($base . $path);
      curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
      curl_setopt($curl, CURLOPT_POST, true);
      curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
      curl_setopt($curl, CURLOPT_HTTPHEADER, array('X-Api-Key: ' . trim(MODULE_PAYMENT_PAYGATE_API_KEY),
                                                   'Content-Type: application/json',
                                                   'Accept: application/json'));
      curl_setopt($curl, CURLOPT_TIMEOUT, 30);
      curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
      curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
      curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
      $response = curl_exec($curl);
      $http_code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
      curl_close($curl);

      if (($response === false) || ($http_code < 200) || ($http_code >= 300)) {
        return false;
      }

      $data = json_decode($response, true);

      return is_array($data) ? $data : false;
    }
  }
?>
