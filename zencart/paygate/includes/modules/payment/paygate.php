<?php
/**
 * paygate.php — Paygate crypto payments module for Zen Cart 1.5.x / 2.x.
 *
 * Flow (the "order-first" redirect pattern, like CoinPayments/BTCPay community modules):
 *   1. Customer picks Paygate on checkout_payment and confirms on checkout_confirmation.
 *   2. checkout_process creates the order locally in the configured "pending" status.
 *   3. after_process() POSTs {base}/v1/checkouts and zen_redirect()s the customer
 *      to the hosted checkout_url. The cart is already emptied by Zen Cart at this point.
 *   4. Paygate calls back ipn_paygate.php (catalog root) with an HMAC-signed webhook;
 *      that file updates the order status. The customer returns to checkout_success.
 *
 * The webhook is the source of truth; the redirect back is cosmetic.
 */
class paygate extends base
{
    protected $_check;
    public $code;
    public $title;
    public $description;
    public $enabled;
    public $sort_order;
    public $order_status;
    public $form_action_url; // intentionally unset: form posts locally to checkout_process

    public function __construct()
    {
        global $order;

        $this->code = 'paygate';
        $this->title = defined('MODULE_PAYMENT_PAYGATE_TEXT_TITLE') ? MODULE_PAYMENT_PAYGATE_TEXT_TITLE : 'Paygate (Crypto)';
        $this->description = defined('MODULE_PAYMENT_PAYGATE_TEXT_DESCRIPTION') ? MODULE_PAYMENT_PAYGATE_TEXT_DESCRIPTION : 'Pay with cryptocurrency via Paygate.';
        $this->sort_order = defined('MODULE_PAYMENT_PAYGATE_SORT_ORDER') ? MODULE_PAYMENT_PAYGATE_SORT_ORDER : null;
        $this->enabled = (defined('MODULE_PAYMENT_PAYGATE_STATUS') && MODULE_PAYMENT_PAYGATE_STATUS == 'True');

        if (null === $this->sort_order) return;

        if (IS_ADMIN_FLAG === true && (!defined('MODULE_PAYMENT_PAYGATE_API_KEY') || MODULE_PAYMENT_PAYGATE_API_KEY == '' || !defined('MODULE_PAYMENT_PAYGATE_API_SECRET') || MODULE_PAYMENT_PAYGATE_API_SECRET == '')) {
            $this->title .= '<span class="alert"> (not configured — needs API key/secret)</span>';
        }

        if (defined('MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID') && (int)MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID > 0) {
            $this->order_status = (int)MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID; // pending / awaiting payment
        }

        if (is_object($order)) $this->update_status();
    }

    public function update_status()
    {
        // No zone restriction implemented; crypto works everywhere.
        if ($this->enabled && (!defined('MODULE_PAYMENT_PAYGATE_API_KEY') || MODULE_PAYMENT_PAYGATE_API_KEY == '')) {
            $this->enabled = false;
        }
    }

    public function javascript_validation()
    {
        return false;
    }

    public function selection()
    {
        return array(
            'id' => $this->code,
            'module' => $this->title,
        );
    }

    public function pre_confirmation_check()
    {
        return false;
    }

    public function confirmation()
    {
        return array('title' => defined('MODULE_PAYMENT_PAYGATE_TEXT_CONFIRMATION') ? MODULE_PAYMENT_PAYGATE_TEXT_CONFIRMATION : $this->description);
    }

    /**
     * No hidden fields: the confirmation form posts locally to checkout_process,
     * the external redirect happens in after_process() once the order exists.
     */
    public function process_button()
    {
        return false;
    }

    public function before_process()
    {
        return false;
    }

    /**
     * Order now exists ($insert_id). Create the hosted checkout and redirect.
     */
    public function after_process()
    {
        global $insert_id, $order, $messageStack;

        $order_id = (int)$insert_id;
        if ($order_id <= 0) return false;

        $currency = isset($_SESSION['currency']) ? $_SESSION['currency'] : (isset($order->info['currency']) ? $order->info['currency'] : DEFAULT_CURRENCY);
        // Amount in the currency the customer saw.
        $amount = $order->info['total'];
        if (isset($order->info['currency_value']) && (float)$order->info['currency_value'] > 0 && isset($order->info['currency']) && $order->info['currency'] != DEFAULT_CURRENCY) {
            // order->info['total'] is stored in the store's default currency; convert.
            $amount = $order->info['total'] * $order->info['currency_value'];
        }
        $amount = number_format((float)$amount, 2, '.', '');

        $store_base = (defined('HTTP_SERVER') ? HTTP_SERVER : '') . (defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/');

        $checkout = $this->createCheckout(array(
            'amount' => (string)$amount,
            'quote_currency' => (string)$currency,
            'order_id' => (string)$order_id,
            'callback_url' => $store_base . 'ipn_paygate.php',
            'success_url' => zen_href_link(FILENAME_CHECKOUT_SUCCESS, '', 'SSL', false),
        ));

        if (!empty($checkout['checkout_url']) && preg_match('#^https?://#i', $checkout['checkout_url'])) {
            $this->addHistory($order_id, (int)$this->order_status, 'Paygate checkout created' . (isset($checkout['id']) ? ' (invoice ' . preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$checkout['id']) . ')' : '') . '. Awaiting crypto payment.');
            zen_redirect($checkout['checkout_url']); // exits
        }

        // API failed: keep the order (it is already placed) but tell the customer.
        $this->addHistory($order_id, (int)$this->order_status, 'Paygate: could not create the hosted checkout — contact the customer to arrange payment.');
        if (is_object($messageStack)) {
            $messageStack->add_session('checkout', defined('MODULE_PAYMENT_PAYGATE_TEXT_ERROR') ? MODULE_PAYMENT_PAYGATE_TEXT_ERROR : 'Could not start the crypto payment. Please contact us.', 'caution');
        }
        return false;
    }

    protected function createCheckout($payload)
    {
        $api_key = defined('MODULE_PAYMENT_PAYGATE_API_KEY') ? trim(MODULE_PAYMENT_PAYGATE_API_KEY) : '';
        if ($api_key === '') return array();
        $base = defined('MODULE_PAYMENT_PAYGATE_BASE_URL') ? rtrim(trim(MODULE_PAYMENT_PAYGATE_BASE_URL), '/') : '';
        if ($base === '') $base = 'https://paygate.love';

        $ch = curl_init($base . '/v1/checkouts');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'X-Api-Key: ' . $api_key,
            'Content-Type: application/json',
            'Accept: application/json',
        ));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $response = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $code < 200 || $code >= 300) {
            error_log('Paygate checkout HTTP ' . $code . ': ' . (string)$response);
            return array();
        }
        $data = json_decode($response, true);
        return is_array($data) ? $data : array();
    }

    protected function addHistory($order_id, $status_id, $comment)
    {
        global $db;
        if ($status_id > 0) {
            $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status = " . (int)$status_id . ", last_modified = now() WHERE orders_id = " . (int)$order_id);
        }
        $sql_data = array(
            'orders_id' => (int)$order_id,
            'orders_status_id' => (int)$status_id,
            'date_added' => 'now()',
            'customer_notified' => 0,
            'comments' => $comment,
        );
        zen_db_perform(TABLE_ORDERS_STATUS_HISTORY, $sql_data);
    }

    public function get_error()
    {
        return false;
    }

    public function check()
    {
        global $db;
        if (!isset($this->_check)) {
            $check_query = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = 'MODULE_PAYMENT_PAYGATE_STATUS'");
            $this->_check = $check_query->RecordCount();
        }
        return $this->_check;
    }

    public function install()
    {
        global $db, $messageStack;
        if (defined('MODULE_PAYMENT_PAYGATE_STATUS')) {
            if (is_object($messageStack)) $messageStack->add_session('Paygate module already installed.', 'error');
            zen_redirect(zen_href_link(FILENAME_MODULES, 'set=payment&module=paygate', 'NONSSL'));
            return 'failed';
        }
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, set_function, date_added) VALUES ('Enable Paygate Module', 'MODULE_PAYMENT_PAYGATE_STATUS', 'True', 'Accept cryptocurrency payments via Paygate?', '6', '1', 'zen_cfg_select_option(array(\'True\', \'False\'), ', now())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) VALUES ('API Key', 'MODULE_PAYMENT_PAYGATE_API_KEY', '', 'Your Paygate API key (merchant dashboard &rarr; API).', '6', '2', now())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) VALUES ('API Secret', 'MODULE_PAYMENT_PAYGATE_API_SECRET', '', 'Your Paygate API secret — used to verify webhook signatures.', '6', '3', now())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) VALUES ('Base URL', 'MODULE_PAYMENT_PAYGATE_BASE_URL', 'https://paygate.love', 'Paygate API base URL. Leave the default unless self-hosting.', '6', '4', now())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added) VALUES ('Sort order of display.', 'MODULE_PAYMENT_PAYGATE_SORT_ORDER', '0', 'Sort order of display. Lowest is displayed first.', '6', '5', now())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, set_function, use_function, date_added) VALUES ('Pending Order Status', 'MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID', '1', 'Status while awaiting crypto payment.', '6', '6', 'zen_cfg_pull_down_order_statuses(', 'zen_get_order_status_name', now())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, set_function, use_function, date_added) VALUES ('Paid Order Status', 'MODULE_PAYMENT_PAYGATE_PAID_STATUS_ID', '2', 'Status when payment is confirmed (paid/overpaid/settled).', '6', '7', 'zen_cfg_pull_down_order_statuses(', 'zen_get_order_status_name', now())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, set_function, use_function, date_added) VALUES ('Hold (Underpaid) Order Status', 'MODULE_PAYMENT_PAYGATE_HOLD_STATUS_ID', '1', 'Status for underpaid invoices — needs manual review.', '6', '8', 'zen_cfg_pull_down_order_statuses(', 'zen_get_order_status_name', now())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, set_function, use_function, date_added) VALUES ('Cancelled Order Status', 'MODULE_PAYMENT_PAYGATE_CANCEL_STATUS_ID', '1', 'Status for expired/cancelled unpaid invoices. Pick your Cancelled status if you have one.', '6', '9', 'zen_cfg_pull_down_order_statuses(', 'zen_get_order_status_name', now())");
    }

    public function remove()
    {
        global $db;
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION . " WHERE configuration_key IN ('" . implode("', '", $this->keys()) . "')");
    }

    public function keys()
    {
        return array(
            'MODULE_PAYMENT_PAYGATE_STATUS',
            'MODULE_PAYMENT_PAYGATE_API_KEY',
            'MODULE_PAYMENT_PAYGATE_API_SECRET',
            'MODULE_PAYMENT_PAYGATE_BASE_URL',
            'MODULE_PAYMENT_PAYGATE_SORT_ORDER',
            'MODULE_PAYMENT_PAYGATE_ORDER_STATUS_ID',
            'MODULE_PAYMENT_PAYGATE_PAID_STATUS_ID',
            'MODULE_PAYMENT_PAYGATE_HOLD_STATUS_ID',
            'MODULE_PAYMENT_PAYGATE_CANCEL_STATUS_ID',
        );
    }
}
