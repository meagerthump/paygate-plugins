<?php
/**
 * Paygate redirect controller — creates the order in an awaiting-payment state,
 * opens a Paygate checkout and redirects the customer to it.
 */
class PaygateRedirectModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        $cart = $this->context->cart;

        if (!$cart->id_customer || !$cart->id_address_delivery || !$cart->id_address_invoice || !$this->module->active) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        // Ensure this module is an authorised payment module for the shop.
        $authorized = false;
        foreach (Module::getPaymentModules() as $m) {
            if ($m['name'] === 'paygate') {
                $authorized = true;
                break;
            }
        }
        if (!$authorized) {
            die($this->module->l('This payment method is not available.', 'redirect'));
        }

        $customer = new Customer($cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        $currency = $this->context->currency;
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);

        // Create the order in the "Awaiting crypto payment" state.
        $this->module->validateOrder(
            (int) $cart->id,
            (int) Configuration::get('PAYGATE_OS_WAITING'),
            $total,
            $this->module->displayName,
            null,
            [],
            (int) $currency->id,
            false,
            $customer->secure_key
        );

        $order_id = (int) $this->module->currentOrder;
        if (!$order_id) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        $checkout = $this->createCheckout($order_id, $total, $currency->iso_code, $customer->secure_key);

        if (!empty($checkout['checkout_url'])) {
            Tools::redirect($checkout['checkout_url']);
        }

        // Checkout creation failed — send the customer to the order history with a notice.
        Tools::redirect('index.php?controller=history');
    }

    private function createCheckout($order_id, $amount, $currency_iso, $secure_key)
    {
        $api_key = trim((string) Configuration::get('PAYGATE_API_KEY'));
        if ($api_key === '') {
            return [];
        }
        $base = rtrim(trim((string) Configuration::get('PAYGATE_BASE_URL')), '/');
        if ($base === '') {
            $base = 'https://paygate.love';
        }

        $success_url = $this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => (int) $this->context->cart->id,
            'id_module' => (int) $this->module->id,
            'id_order' => (int) $order_id,
            'key' => $secure_key,
        ]);

        $body = json_encode([
            'amount' => number_format((float) $amount, 2, '.', ''),
            'quote_currency' => $currency_iso,
            'order_id' => (string) $order_id,
            'callback_url' => $this->context->link->getModuleLink('paygate', 'webhook', [], true),
            'success_url' => $success_url,
        ]);

        $ch = curl_init($base . '/v1/checkouts');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'X-Api-Key: ' . $api_key,
            'Content-Type: application/json',
            'Accept: application/json',
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $code < 200 || $code >= 300) {
            PrestaShopLogger::addLog('Paygate checkout HTTP ' . $code . ': ' . (string) $response, 2);
            return [];
        }
        $data = json_decode($response, true);
        return is_array($data) ? $data : [];
    }
}
