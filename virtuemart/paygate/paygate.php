<?php
/**
 * @package    VirtueMart
 * @subpackage payment
 * @author     Paygate
 * @copyright  Copyright (C) 2026 Paygate. All rights reserved.
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU/GPL v3
 *
 * Paygate crypto payment plugin for VirtueMart 3.x / 4.x.
 *
 * Flow:
 *  - plgVmConfirmedOrder(): creates a checkout via POST {base_url}/v1/checkouts and
 *    redirects the browser to the returned checkout_url.
 *  - plgVmOnPaymentNotification(): server-to-server webhook (IPN) handler. Verifies the
 *    HMAC-SHA256 signature over the raw body, then maps the invoice status to a VM order
 *    state. Idempotent (stores the invoice id).
 *  - plgVmOnPaymentResponseReceived(): browser return (success_url) handler, redirects the
 *    shopper to the order-done page.
 *
 * Modelled 1:1 on the structure of the official BTCPay Server VirtueMart plugin
 * (github.com/btcpayserver/joomla-virtuemart) which itself follows the VirtueMart
 * "standard"/"paypal" vmPSPlugin conventions.
 */

defined('_JEXEC') or die('Direct Access to ' . basename(__FILE__) . ' is not allowed.');

if (!class_exists('vmPSPlugin')) {
    require(JPATH_VM_PLUGINS . DIRECTORY_SEPARATOR . 'vmpsplugin.php');
}

class plgVmPaymentPaygate extends vmPSPlugin
{
    // instance of class
    public static $_this = false;

    function __construct(&$subject, $config)
    {
        parent::__construct($subject, $config);

        $this->_loggable  = true;
        $this->_tablepkey = 'id';
        $this->_tableId   = 'id';
        $this->tableFields = array_keys($this->getTableSQLFields());

        $varsToPush = $this->getVarsToPush();
        $this->setConfigParameterable($this->_configTableFieldName, $varsToPush);
    }

    //===============================================================================
    // BACKEND / INSTALL
    //===============================================================================

    function plgVmDeclarePluginParamsPayment($name, $id, &$data)
    {
        return $this->declarePluginParams('payment', $name, $id, $data);
    }

    function plgVmDeclarePluginParamsPaymentVM3(&$data)
    {
        return $this->declarePluginParams('payment', $data);
    }

    function plgVmSetOnTablePluginParamsPayment($name, $id, &$table)
    {
        return $this->setOnTablePluginParams($name, $id, $table);
    }

    protected function getVmPluginCreateTableSQL()
    {
        return $this->createTableSQL('Payment Paygate Table');
    }

    /**
     * Fields to create the payment table #__virtuemart_payment_plg_paygate
     *
     * @return array
     */
    function getTableSQLFields()
    {
        return array(
            'id'                          => 'bigint(1) unsigned NOT NULL AUTO_INCREMENT',
            'virtuemart_order_id'         => 'int(11) UNSIGNED',
            'order_number'                => 'char(64)',
            'virtuemart_paymentmethod_id' => 'mediumint(1) UNSIGNED',
            'payment_name'                => 'char(255) NOT NULL DEFAULT \'\'',
            'payment_order_total'         => 'decimal(30,8) NOT NULL DEFAULT \'0.00000000\'',
            'payment_currency'            => 'char(3)',
            'cost_per_transaction'        => 'decimal(10,2)',
            'cost_percent_total'          => 'decimal(10,2)',
            'tax_id'                      => 'smallint(1)',
            'user_session'                => 'varchar(255)',
            // Paygate data
            'paygate_invoice_id'          => 'char(64)',
            'paygate_invoice_status'      => 'char(20)',
            'paygate_checkout_url'        => 'varchar(512)',
        );
    }

    /**
     * We must reimplement this trigger for Joomla 1.7+
     *
     * @author Valerie Isaksen
     */
    function plgVmOnStoreInstallPaymentPluginTable($jplugin_id)
    {
        return $this->onStoreInstallPluginTable($jplugin_id);
    }

    //===============================================================================
    // CHECKOUT: create the Paygate checkout and redirect the browser
    //===============================================================================

    /**
     * This method is called after the shopper confirms the purchase in checkout.
     * It creates the Paygate checkout and redirects to checkout_url.
     */
    function plgVmConfirmedOrder($cart, $order)
    {
        $pm_id = $order['details']['BT']->virtuemart_paymentmethod_id;
        if (!($method = $this->getVmPluginMethod($pm_id))) {
            return null; // Another method was selected, do nothing
        }
        if (!$this->selectedThisElement($method->payment_element)) {
            return false;
        }

        if (!class_exists('VirtueMartModelOrders')) {
            require(JPATH_VM_ADMINISTRATOR . DIRECTORY_SEPARATOR . 'models' . DIRECTORY_SEPARATOR . 'orders.php');
        }

        $session        = JFactory::getSession();
        $return_context = $session->getId();

        $lang = JFactory::getLanguage();
        $lang->load('com_virtuemart', JPATH_ADMINISTRATOR);

        $order_id       = $order['details']['BT']->virtuemart_order_id;
        $order_number   = $order['details']['BT']->order_number;
        $order_total    = round((float) $order['details']['BT']->order_total, 2);
        $order_currency = $this->getOrderCurrencyCode($order);

        if ($order_total <= 0) {
            vmInfo(vmText::_('VMPAYMENT_PAYGATE_PAYMENT_AMOUNT_INCORRECT'));
            return false;
        }

        // URLs the gateway should call back / return the shopper to.
        $callback_url = JURI::root() . 'index.php?option=com_virtuemart&view=pluginresponse'
            . '&task=pluginnotification&on=' . urlencode($order_number) . '&pm=' . $pm_id;
        $success_url  = JURI::root() . 'index.php?option=com_virtuemart&view=pluginresponse'
            . '&task=pluginresponsereceived&on=' . urlencode($order_number) . '&pm=' . $pm_id;

        $payload = array(
            'amount'         => number_format($order_total, 2, '.', ''),
            'quote_currency' => $order_currency,
            'order_id'       => $order_number,
            'callback_url'   => $callback_url,
            'success_url'    => $success_url,
        );

        $response = $this->paygateCreateCheckout($method, $payload);

        if (empty($response) || empty($response['checkout_url'])) {
            $this->logInfo('Paygate: failed to create checkout for order ' . $order_number, 'error');
            self::redirectToCart('VMPAYMENT_PAYGATE_ERROR_CREATING_CHECKOUT');
            return false;
        }

        $checkout_url = $response['checkout_url'];
        $invoice_id   = isset($response['id']) ? $response['id']
            : (isset($response['invoice_id']) ? $response['invoice_id'] : '');

        // Persist to plugin table.
        $dbValues = array();
        $dbValues['user_session']                = $return_context;
        $dbValues['order_number']                = $order_number;
        $dbValues['payment_name']                = $this->renderPluginName($method, $order);
        $dbValues['virtuemart_paymentmethod_id'] = $cart->virtuemart_paymentmethod_id;
        $dbValues['payment_order_total']         = $order_total;
        $dbValues['payment_currency']            = $order_currency;
        $dbValues['cost_per_transaction']        = $method->cost_per_transaction;
        $dbValues['cost_percent_total']          = $method->cost_percent_total;
        $dbValues['tax_id']                      = $method->tax_id;
        $dbValues['paygate_invoice_id']          = $invoice_id;
        $dbValues['paygate_invoice_status']      = 'new';
        $dbValues['paygate_checkout_url']        = $checkout_url;
        $this->storePSPluginInternalData($dbValues);

        // Assign the pending status to the order.
        $modelOrder                 = VmModel::getModel('orders');
        $order['order_status']      = $method->status_pending;
        $order['customer_notified'] = 1;
        $order['comments']          = vmText::sprintf('VMPAYMENT_PAYGATE_ORDER_CREATED', $order_number);
        $modelOrder->updateStatusForOneOrder($order_id, $order, true);

        // The order is not "done" until confirmed by the gateway.
        $cart->_confirmDone   = false;
        $cart->_dataValidated = false;
        $cart->setCartIntoSession();
        $cart->emptyCart();

        // Redirect the browser to the Paygate checkout page.
        $html = $this->renderRedirectForm($checkout_url);
        vRequest::setVar('html', $html);

        return true;
    }

    /**
     * Build a self-submitting HTML form / JS redirect to the checkout URL.
     * VirtueMart echoes the returned HTML on the "order confirmed" step.
     */
    protected function renderRedirectForm($checkout_url)
    {
        $safe = htmlspecialchars($checkout_url, ENT_QUOTES, 'UTF-8');
        $text = vmText::_('VMPAYMENT_PAYGATE_REDIRECT_MESSAGE');

        $html  = '<div style="text-align:center;padding:20px">' . $text . '</div>' . "\n";
        $html .= '<form action="' . $safe . '" method="get" name="vm_paygate_form" id="vm_paygate_form">' . "\n";
        $html .= '<noscript><input type="submit" value="'
            . htmlspecialchars(vmText::_('VMPAYMENT_PAYGATE_CONTINUE'), ENT_QUOTES, 'UTF-8')
            . '" /></noscript>' . "\n";
        $html .= '</form>' . "\n";
        $html .= '<script type="text/javascript">window.location.href = ' . json_encode($checkout_url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>' . "\n";

        return $html;
    }

    //===============================================================================
    // WEBHOOK (IPN): server-to-server notification, verify signature, update order
    //===============================================================================

    /**
     * plgVmOnPaymentNotification
     * Fired for the notification (IPN) URL. Verifies the HMAC signature and updates
     * the order. Does NOT render the shopper page.
     */
    function plgVmOnPaymentNotification()
    {
        if (!class_exists('VirtueMartModelOrders')) {
            require(JPATH_VM_ADMINISTRATOR . DIRECTORY_SEPARATOR . 'models' . DIRECTORY_SEPARATOR . 'orders.php');
        }

        $pm_id = vRequest::getInt('pm', 0);
        if (!($method = $this->getVmPluginMethod($pm_id))) {
            return null; // Another method was selected, do nothing
        }
        if (!$this->selectedThisElement($method->payment_element)) {
            return false;
        }
        $this->_currentMethod = $method;

        $raw = file_get_contents('php://input');

        // Verify HMAC-SHA256 signature over the raw request body.
        if (!$this->verifySignature($method, $raw)) {
            $this->logInfo('Paygate: invalid webhook signature, rejecting.', 'error');
            $this->respondError(401, 'invalid signature');
            return true;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['invoice']) || !is_array($data['invoice'])) {
            $this->logInfo('Paygate: malformed webhook payload.', 'error');
            $this->respondError(400, 'bad payload');
            return true;
        }

        $invoice        = $data['invoice'];
        $invoice_id     = isset($invoice['id']) ? (string) $invoice['id'] : '';
        $invoice_status = isset($invoice['status']) ? strtolower((string) $invoice['status']) : '';
        $order_ref      = isset($invoice['order_id']) ? (string) $invoice['order_id'] : '';

        // Locate the order. Prefer our stored invoice id, fall back to order_number.
        $payment_table = null;
        if ($invoice_id !== '') {
            $payment_table = $this->getDataByInvoiceId($invoice_id);
        }
        if (!$payment_table && $order_ref !== '') {
            $candidate = $this->getDataByOrderNumber($order_ref);
            // Only accept the fallback match if the row belongs to this payment
            // method and is not already bound to a different Paygate invoice.
            if ($candidate
                && (int) $candidate->virtuemart_paymentmethod_id === (int) $pm_id
                && (empty($candidate->paygate_invoice_id) || $candidate->paygate_invoice_id === $invoice_id)) {
                $payment_table = $candidate;
            }
        }
        if (!$payment_table) {
            $this->logInfo('Paygate: no matching order for invoice ' . $invoice_id . ' / ' . $order_ref, 'error');
            $this->respondError(404, 'order not found');
            return true;
        }

        $virtuemart_order_id = $payment_table->virtuemart_order_id;
        $order_number        = $payment_table->order_number;

        // Idempotency: if this invoice already reached a terminal state we recorded,
        // and the incoming status is identical, do nothing.
        if ($invoice_id !== ''
            && $payment_table->paygate_invoice_id === $invoice_id
            && strtolower((string) $payment_table->paygate_invoice_status) === $invoice_status
            && $this->isTerminalStatus($invoice_status)) {
            $this->respondOk('duplicate');
            return true;
        }

        // Idempotency: never downgrade an order that we already recorded as paid.
        // Once a success status is stored, ignore any later hold/cancel webhook.
        if ($this->isSuccessStatus(strtolower((string) $payment_table->paygate_invoice_status))
            && !$this->isSuccessStatus($invoice_status)) {
            // Do NOT overwrite the stored success status: a later, different
            // non-success webhook would otherwise bypass this guard.
            $this->respondOk('already paid, not downgrading');
            return true;
        }

        $new_status = $this->mapStatusToOrderState($method, $invoice_status);
        if ($new_status === null) {
            // Non-actionable status (e.g. "new", "pending" for a not-yet-paid invoice):
            // just record it.
            $this->updatePluginRow($payment_table, $invoice_id, $invoice_status);
            $this->respondOk('noop');
            return true;
        }

        $order = array(
            'order_status'      => $new_status,
            'customer_notified' => 1,
            'comments'          => vmText::sprintf('VMPAYMENT_PAYGATE_WEBHOOK_STATUS', $invoice_status, $order_number),
        );
        $modelOrder = VmModel::getModel('orders');
        $modelOrder->updateStatusForOneOrder($virtuemart_order_id, $order, true);

        // Store the invoice id + status for idempotency / traceability.
        $this->updatePluginRow($payment_table, $invoice_id, $invoice_status);

        $this->respondOk('ok');
        return true;
    }

    /**
     * plgVmOnPaymentResponseReceived
     * Fired when the shopper's browser returns from the gateway (success_url).
     * Redirects them to the order-done page. Order state is authoritatively set by
     * the webhook, but we also refresh it here as a fallback.
     *
     * @author Valerie Isaksen
     */
    function plgVmOnPaymentResponseReceived(&$html)
    {
        if (!class_exists('VirtueMartCart')) {
            require(JPATH_VM_SITE . DIRECTORY_SEPARATOR . 'helpers' . DIRECTORY_SEPARATOR . 'cart.php');
        }
        if (!class_exists('VirtueMartModelOrders')) {
            require(JPATH_VM_ADMINISTRATOR . DIRECTORY_SEPARATOR . 'models' . DIRECTORY_SEPARATOR . 'orders.php');
        }

        $order_number = vRequest::getString('on', '');
        $pm_id        = vRequest::getInt('pm', 0);

        if (empty($order_number) || empty($pm_id) || !$this->selectedThisByMethodId($pm_id)) {
            return null;
        }

        if (!($virtuemart_order_id = VirtueMartModelOrders::getOrderIdByOrderNumber($order_number))) {
            $this->logInfo('Paygate: getOrderIdByOrderNumber not found on return.', 'error');
            return null;
        }
        if (!($payment_table = $this->getDataByOrderNumber($order_number))) {
            $this->logInfo('Paygate: payment row not found on return.', 'error');
            return null;
        }
        if (!($method = $this->getVmPluginMethod($payment_table->virtuemart_paymentmethod_id))) {
            return null;
        }

        $orderModel = new VirtueMartModelOrders();
        $order_info = $orderModel->getOrder($virtuemart_order_id);

        $html = $this->renderReturnMessage($method, $order_info);

        $cart = VirtueMartCart::getCart();
        $cart->emptyCart();

        return true;
    }

    protected function renderReturnMessage($method, $order_info)
    {
        $status = isset($order_info['details']['BT']->order_status)
            ? $order_info['details']['BT']->order_status : '';

        if ($status === $method->status_success) {
            $msg = vmText::_('VMPAYMENT_PAYGATE_PAYMENT_CONFIRMED');
        } elseif ($status === $method->status_cancelled) {
            $msg = vmText::_('VMPAYMENT_PAYGATE_PAYMENT_CANCELLED');
        } else {
            $msg = vmText::_('VMPAYMENT_PAYGATE_PAYMENT_PENDING');
        }

        return '<div class="vmpayment-paygate-return">' . $msg . '</div>';
    }

    //===============================================================================
    // Paygate API + helpers
    //===============================================================================

    /**
     * POST {base_url}/v1/checkouts with the X-Api-Key header.
     *
     * @return array|null decoded JSON response or null on failure
     */
    protected function paygateCreateCheckout($method, array $payload)
    {
        $base_url = rtrim(trim($method->base_url), '/');
        if ($base_url === '') {
            $base_url = 'https://paygate.love';
        }
        $endpoint = $base_url . '/v1/checkouts';
        $body     = json_encode($payload);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, array(
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => array(
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Api-Key: ' . trim($method->api_key),
            ),
        ));

        $result   = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($result === false) {
            $this->logInfo('Paygate: cURL error creating checkout: ' . $curlErr, 'error');
            return null;
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            $this->logInfo('Paygate: checkout HTTP ' . $httpCode . ' body: ' . $result, 'error');
            return null;
        }

        $decoded = json_decode($result, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Verify the HMAC-SHA256 signature of the raw webhook body against api_secret,
     * read from the X-Signature header. Uses a constant-time comparison.
     */
    protected function verifySignature($method, $raw)
    {
        $secret = trim($method->api_secret);
        if ($secret === '') {
            return false;
        }

        $provided = '';
        if (isset($_SERVER['HTTP_X_SIGNATURE'])) {
            $provided = trim($_SERVER['HTTP_X_SIGNATURE']);
        } elseif (function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strtolower($k) === 'x-signature') {
                    $provided = trim($v);
                    break;
                }
            }
        }
        if ($provided === '') {
            return false;
        }

        // Allow "sha256=<hex>" prefixed values too.
        if (stripos($provided, 'sha256=') === 0) {
            $provided = substr($provided, 7);
        }

        $expected = hash_hmac('sha256', $raw, $secret);

        return hash_equals($expected, $provided);
    }

    /**
     * Map a Paygate invoice status to a configured VirtueMart order state,
     * or null if the status is not actionable.
     */
    protected function mapStatusToOrderState($method, $status)
    {
        switch ($status) {
            case 'paid':
            case 'overpaid':
            case 'settled':
            case 'confirmed':
            case 'complete':
            case 'completed':
                return $method->status_success;

            case 'underpaid':
            case 'partial':
                return $method->status_hold;

            case 'expired':
            case 'cancelled':
            case 'canceled':
            case 'failed':
                return $method->status_cancelled;

            default:
                return null; // new / pending / detected — not actionable yet
        }
    }

    protected function isSuccessStatus($status)
    {
        return in_array($status, array(
            'paid', 'overpaid', 'settled', 'confirmed', 'complete', 'completed',
        ), true);
    }

    protected function isTerminalStatus($status)
    {
        return in_array($status, array(
            'paid', 'overpaid', 'settled', 'confirmed', 'complete', 'completed',
            'expired', 'cancelled', 'canceled', 'failed',
        ), true);
    }

    /**
     * Load a plugin-table row by Paygate invoice id.
     */
    public function getDataByInvoiceId($invoice_id)
    {
        if (!vmTable::checkTableExists(substr($this->_tablename, 3))) {
            return false;
        }
        $db = JFactory::getDBO();
        $q  = 'SELECT * FROM `' . $this->_tablename . '` WHERE `paygate_invoice_id` = '
            . $db->quote($invoice_id) . ' LIMIT 1';
        $db->setQuery($q);
        return $db->loadObject();
    }

    /**
     * Persist invoice id + status onto an existing plugin row.
     */
    protected function updatePluginRow($payment_table, $invoice_id, $invoice_status)
    {
        $dbValues = array();
        $dbValues['id']                          = $payment_table->id;
        $dbValues['virtuemart_order_id']         = $payment_table->virtuemart_order_id;
        $dbValues['order_number']                = $payment_table->order_number;
        $dbValues['payment_name']                = $payment_table->payment_name;
        $dbValues['virtuemart_paymentmethod_id'] = $payment_table->virtuemart_paymentmethod_id;
        $dbValues['payment_order_total']         = $payment_table->payment_order_total;
        $dbValues['payment_currency']            = $payment_table->payment_currency;
        $dbValues['cost_per_transaction']        = $payment_table->cost_per_transaction;
        $dbValues['cost_percent_total']          = $payment_table->cost_percent_total;
        $dbValues['tax_id']                      = $payment_table->tax_id;
        $dbValues['user_session']                = $payment_table->user_session;
        $dbValues['paygate_checkout_url']        = $payment_table->paygate_checkout_url;
        if ($invoice_id !== '') {
            $dbValues['paygate_invoice_id'] = $invoice_id;
        } else {
            $dbValues['paygate_invoice_id'] = $payment_table->paygate_invoice_id;
        }
        $dbValues['paygate_invoice_status'] = $invoice_status;

        $this->storePSPluginInternalData($dbValues, 'id', $payment_table->id);
    }

    /**
     * Resolve the order's currency 3-letter code.
     */
    protected function getOrderCurrencyCode($order)
    {
        $currencyId = isset($order['details']['BT']->order_currency)
            ? $order['details']['BT']->order_currency : null;

        if ($currencyId && is_numeric($currencyId)) {
            if (!class_exists('VirtueMartModelCurrency')) {
                require(JPATH_VM_ADMINISTRATOR . DIRECTORY_SEPARATOR . 'models' . DIRECTORY_SEPARATOR . 'currency.php');
            }
            $currencyModel = VmModel::getModel('currency');
            $currency      = $currencyModel->getCurrency($currencyId);
            if ($currency && !empty($currency->currency_code_3)) {
                return $currency->currency_code_3;
            }
        }
        if (is_string($currencyId) && strlen($currencyId) === 3) {
            return strtoupper($currencyId);
        }
        return 'USD';
    }

    protected function respondOk($msg = 'ok')
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            header('HTTP/1.1 200 OK');
            header('Content-Type: application/json');
        }
        echo json_encode(array('status' => 'ok', 'detail' => $msg));
        jexit();
    }

    protected function respondError($code, $msg)
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            $texts = array(
                400 => '400 Bad Request',
                401 => '401 Unauthorized',
                404 => '404 Not Found',
            );
            $line = isset($texts[$code]) ? $texts[$code] : ($code . ' Error');
            header('HTTP/1.1 ' . $line);
            header('Content-Type: application/json');
        }
        echo json_encode(array('status' => 'error', 'detail' => $msg));
        jexit();
    }

    private static function redirectToCart($message = 'VMPAYMENT_PAYGATE_ERROR_DEFAULT')
    {
        $app = JFactory::getApplication();
        $app->enqueueMessage(vmText::_($message), 'error');
        $app->redirect(JRoute::_('index.php?option=com_virtuemart&view=cart&Itemid=' . vRequest::getInt('Itemid'), false));
        die();
    }

    //===============================================================================
    // Standard vmPSPlugin frontend/backend boilerplate (as in the real plugins)
    //===============================================================================

    function plgVmOnShowOrderBEPayment($virtuemart_order_id, $virtuemart_payment_id)
    {
        if (!$this->selectedThisByMethodId($virtuemart_payment_id)) {
            return null;
        }
        $db = JFactory::getDBO();
        $db->setQuery('SELECT * FROM `' . $this->_tablename . '` WHERE `virtuemart_order_id` = '
            . (int) $virtuemart_order_id);
        if (!($payment_table = $db->loadObject())) {
            return '';
        }

        $html  = '<table class="adminlist">' . "\n";
        $html .= $this->getHtmlHeaderBE();
        $html .= $this->getHtmlRowBE('PAYGATE_PAYMENT_NAME', $payment_table->payment_name);
        $html .= $this->getHtmlRowBE('PAYGATE_PAYMENT_TOTAL_CURRENCY',
            $payment_table->payment_order_total . ' ' . $payment_table->payment_currency);
        $html .= $this->getHtmlRowBE('PAYGATE_INVOICE_ID', $payment_table->paygate_invoice_id);
        $html .= $this->getHtmlRowBE('PAYGATE_INVOICE_STATUS', $payment_table->paygate_invoice_status);
        $html .= '</table>' . "\n";

        return $html;
    }

    function getCosts(VirtueMartCart $cart, $method, $cart_prices)
    {
        if (preg_match('/%$/', $method->cost_percent_total)) {
            $cost_percent_total = substr($method->cost_percent_total, 0, -1);
        } else {
            $cost_percent_total = $method->cost_percent_total;
        }
        return ((float) $method->cost_per_transaction
            + ((float) $cart_prices['salesPrice'] * (float) $cost_percent_total * 0.01));
    }

    protected function checkConditions($cart, $method, $cart_prices)
    {
        $address = (($cart->ST == 0) ? $cart->BT : $cart->ST);
        $method->min_amount = (!empty($method->min_amount) ? $method->min_amount : 0);
        $method->max_amount = (!empty($method->max_amount) ? $method->max_amount : 0);

        $amount = $cart_prices['salesPrice'];
        $amount_cond = ($amount >= $method->min_amount && $amount <= $method->max_amount)
            || ($method->min_amount <= $amount && $method->max_amount == 0);
        if (!$amount_cond) {
            return false;
        }

        $countries = array();
        if (!empty($method->countries)) {
            $countries = is_array($method->countries) ? $method->countries : array($method->countries);
        }
        if (!is_array($address)) {
            $address = array('virtuemart_country_id' => 0);
        }
        if (!isset($address['virtuemart_country_id'])) {
            $address['virtuemart_country_id'] = 0;
        }
        if (count($countries) == 0 || in_array($address['virtuemart_country_id'], $countries)) {
            return true;
        }
        return false;
    }

    public function plgVmOnSelectCheckPayment(VirtueMartCart $cart, &$msg)
    {
        return $this->OnSelectCheck($cart);
    }

    public function plgVmDisplayListFEPayment(VirtueMartCart $cart, $selected = 0, &$htmlIn)
    {
        return $this->displayListFE($cart, $selected, $htmlIn);
    }

    public function plgVmonSelectedCalculatePricePayment(VirtueMartCart $cart, array &$cart_prices, &$cart_prices_name)
    {
        return $this->onSelectedCalculatePrice($cart, $cart_prices, $cart_prices_name);
    }

    function plgVmgetPaymentCurrency($virtuemart_paymentmethod_id, &$paymentCurrencyId)
    {
        if (!($method = $this->getVmPluginMethod($virtuemart_paymentmethod_id))) {
            return null;
        }
        if (!$this->selectedThisElement($method->payment_element)) {
            return false;
        }
        $this->getPaymentCurrency($method);
        $paymentCurrencyId = $method->payment_currency;
    }

    function plgVmOnCheckAutomaticSelectedPayment(VirtueMartCart $cart, array $cart_prices = array(), &$paymentCounter)
    {
        return $this->onCheckAutomaticSelected($cart, $cart_prices, $paymentCounter);
    }

    public function plgVmOnShowOrderFEPayment($virtuemart_order_id, $virtuemart_paymentmethod_id, &$payment_name)
    {
        $this->onShowOrderFE($virtuemart_order_id, $virtuemart_paymentmethod_id, $payment_name);
    }

    function plgVmonShowOrderPrintPayment($order_number, $method_id)
    {
        return $this->onShowOrderPrint($order_number, $method_id);
    }
}

// No closing tag
