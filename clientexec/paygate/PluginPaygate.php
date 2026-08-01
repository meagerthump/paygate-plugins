<?php
/**
 * Paygate — Crypto Payments gateway plugin for ClientExec.
 *
 * Thin adapter over Paygate's hosted-checkout HTTP API (https://paygate.love).
 * Creates a checkout via POST {base_url}/v1/checkouts and redirects the
 * customer to the hosted payment page. Payment confirmation happens only via
 * the signed webhook (see PluginPaygateCallback.php).
 *
 * Install path: plugins/gateways/paygate/
 */

require_once 'modules/admin/models/GatewayPlugin.php';
require_once 'modules/billing/models/class.gateway.plugin.php';

class PluginPaygate extends GatewayPlugin
{
    public function getVariables()
    {
        $variables = array(
            lang('Plugin Name') => array(
                'type' => 'hidden',
                'description' => lang('How CE sees this plugin ( not to be confused with the Signup Name )'),
                'value' => 'Paygate'
            ),
            lang('API Base URL') => array(
                'type' => 'text',
                'description' => lang('Paygate API base URL. Leave as default unless instructed.'),
                'value' => 'https://paygate.love'
            ),
            lang('API Key') => array(
                'type' => 'text',
                'description' => lang('Your Paygate API key (Paygate cabinet -> Settings -> API).'),
                'value' => ''
            ),
            lang('API Secret') => array(
                'type' => 'password',
                'description' => lang('Your Paygate API secret, used to verify webhook signatures.'),
                'value' => ''
            ),
            lang('Invoice After Signup') => array(
                'type' => 'yesno',
                'description' => lang('Select YES if you want an invoice sent to the client after signup is complete.'),
                'value' => '1'
            ),
            lang('Signup Name') => array(
                'type' => 'text',
                'description' => lang('Select the name to display in the signup process for this payment type.'),
                'value' => 'Crypto (Paygate)'
            )
        );
        return $variables;
    }

    public function credit($params)
    {
        return $this->user->lang('This payment gateway does not support refunds.');
    }

    /**
     * Stable, install-unique order id: "<host>:<invoiceNumber>".
     */
    private function buildOrderId($params)
    {
        $host = parse_url((string) $params['clientExecURL'], PHP_URL_HOST);
        $host = $host ? preg_replace('/[^a-z0-9.\-]/i', '', $host) : 'clientexec';
        return $host . ':' . $params['invoiceNumber'];
    }

    public function singlePayment($params)
    {
        $baseUrl = rtrim(trim((string) $this->getVariable('API Base URL')), '/');
        if ($baseUrl == '') {
            $baseUrl = 'https://paygate.love';
        }
        $apiKey = trim((string) $this->getVariable('API Key'));
        if ($apiKey == '') {
            CE_Lib::log(4, 'Paygate: API Key is not configured');
            echo 'Crypto payment is not configured. Please contact support.';
            die();
        }

        $callbackURL = $params['clientExecURL'] . '/plugins/gateways/paygate/callback.php';

        if (isset($params['isSignup']) && $params['isSignup'] == 1) {
            if ($this->settings->get('Signup Completion URL') != '') {
                $returnURL = $this->settings->get('Signup Completion URL') . '?success=1';
            } else {
                $returnURL = $params['clientExecURL'] . '/order.php?step=complete&pass=1';
            }
        } else {
            $returnURL = $params['invoiceviewURLSuccess'];
        }

        $body = array(
            'amount' => number_format((float) $params['invoiceTotal'], 2, '.', ''),
            'quote_currency' => isset($params['currencytype']) && $params['currencytype'] != ''
                ? $params['currencytype']
                : $this->settings->get('Default Currency'),
            'order_id' => $this->buildOrderId($params),
            'callback_url' => $callbackURL,
            'success_url' => $returnURL
        );

        $ch = curl_init($baseUrl . '/v1/checkouts');
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => array(
                'X-Api-Key: ' . $apiKey,
                'Content-Type: application/json',
                'Accept: application/json'
            ),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ));
        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            CE_Lib::log(4, 'Paygate create checkout failed: HTTP ' . $httpCode . ' ' . ($curlErr ? $curlErr : (string) $response));
            echo 'Unable to start the crypto payment. Please try again later.';
            die();
        }

        $data = json_decode($response, true);
        if (empty($data['checkout_url'])) {
            CE_Lib::log(4, 'Paygate create checkout: no checkout_url in response: ' . (string) $response);
            echo 'Unable to start the crypto payment. Please try again later.';
            die();
        }

        $checkoutURL = htmlspecialchars($data['checkout_url'], ENT_QUOTES, 'UTF-8');

        // Auto-submitting redirect form to the hosted checkout page.
        $htmlForm = '<form action="' . $checkoutURL . '" method="get" name="frmPaygate">';
        $htmlForm .= '<noscript><input type="submit" value="Pay with Crypto" /></noscript>';
        $htmlForm .= "</form>\n";
        $htmlForm .= "<script language=\"JavaScript\">\n";
        $htmlForm .= "document.forms['frmPaygate'].submit();\n";
        $htmlForm .= "</script>\n";

        echo $htmlForm;
        die();
    }

    public function autopayment($params)
    {
        // Recurring/stored payments are not supported for crypto checkouts.
    }
}
