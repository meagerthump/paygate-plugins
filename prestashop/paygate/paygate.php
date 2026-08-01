<?php
/**
 * Paygate — crypto payments for PrestaShop 1.7 / 8.
 *
 * Thin adapter over Paygate's hosted-checkout HTTP API. The customer is redirected
 * to a hosted checkout to pick a coin/network; payment completion is confirmed by a
 * signed webhook (HMAC-SHA256). The module never holds funds or keys beyond the
 * merchant's own API credentials.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class Paygate extends PaymentModule
{
    public function __construct()
    {
        $this->name = 'paygate';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.1';
        $this->author = 'Paygate';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => '8.99.99'];
        $this->bootstrap = true;
        $this->currencies = true;
        $this->currencies_mode = 'checkout';

        parent::__construct();

        $this->displayName = $this->l('Paygate — Crypto Payments');
        $this->description = $this->l('Accept non-custodial crypto payments (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins) via Paygate. The customer is redirected to a hosted checkout to pick a coin and network.');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall Paygate?');
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('displayPaymentReturn')
            && $this->createWaitingState()
            && Configuration::updateValue('PAYGATE_BASE_URL', 'https://paygate.love')
            && Configuration::updateValue('PAYGATE_API_KEY', '')
            && Configuration::updateValue('PAYGATE_API_SECRET', '');
    }

    public function uninstall()
    {
        return Configuration::deleteByName('PAYGATE_BASE_URL')
            && Configuration::deleteByName('PAYGATE_API_KEY')
            && Configuration::deleteByName('PAYGATE_API_SECRET')
            && parent::uninstall();
    }

    /** Create a dedicated "Awaiting Paygate payment" order state once. */
    private function createWaitingState()
    {
        if (Configuration::get('PAYGATE_OS_WAITING')) {
            return true;
        }
        $state = new OrderState();
        $state->name = [];
        foreach (Language::getLanguages(false) as $lang) {
            $state->name[$lang['id_lang']] = 'Awaiting crypto payment (Paygate)';
        }
        $state->send_email = false;
        $state->color = '#4169E1';
        $state->hidden = false;
        $state->delivery = false;
        $state->logable = false;
        $state->invoice = false;
        $state->paid = false;
        if ($state->add()) {
            Configuration::updateValue('PAYGATE_OS_WAITING', (int) $state->id);
        }
        return true;
    }

    /** Admin settings page. */
    public function getContent()
    {
        $output = '';
        if (Tools::isSubmit('submitPaygate')) {
            Configuration::updateValue('PAYGATE_BASE_URL', rtrim(trim((string) Tools::getValue('PAYGATE_BASE_URL')), '/'));
            Configuration::updateValue('PAYGATE_API_KEY', trim((string) Tools::getValue('PAYGATE_API_KEY')));
            Configuration::updateValue('PAYGATE_API_SECRET', trim((string) Tools::getValue('PAYGATE_API_SECRET')));
            $output .= $this->displayConfirmation($this->l('Settings updated'));
        }
        $webhook = $this->context->link->getModuleLink($this->name, 'webhook', [], true);
        $output .= '<div class="alert alert-info">' . $this->l('Webhook URL (wired automatically as callback_url): ') . '<code>' . htmlspecialchars($webhook) . '</code></div>';
        return $output . $this->renderForm();
    }

    private function renderForm()
    {
        $fields_form = [
            'form' => [
                'legend' => ['title' => $this->l('Paygate settings'), 'icon' => 'icon-cogs'],
                'input' => [
                    ['type' => 'text', 'label' => $this->l('API Base URL'), 'name' => 'PAYGATE_BASE_URL', 'desc' => $this->l('Leave as https://paygate.love unless instructed otherwise.')],
                    ['type' => 'text', 'label' => $this->l('API Key'), 'name' => 'PAYGATE_API_KEY', 'desc' => $this->l('Paygate cabinet → Store → Settings.')],
                    ['type' => 'password', 'label' => $this->l('API Secret'), 'name' => 'PAYGATE_API_SECRET', 'desc' => $this->l('Used to verify webhook signatures. Never share it.')],
                ],
                'submit' => ['title' => $this->l('Save')],
            ],
        ];

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->submit_action = 'submitPaygate';
        $helper->fields_value = [
            'PAYGATE_BASE_URL' => Configuration::get('PAYGATE_BASE_URL'),
            'PAYGATE_API_KEY' => Configuration::get('PAYGATE_API_KEY'),
            'PAYGATE_API_SECRET' => Configuration::get('PAYGATE_API_SECRET'),
        ];

        return $helper->generateForm([$fields_form]);
    }

    /** Offer Paygate as a payment option at checkout. */
    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return [];
        }
        if (!Configuration::get('PAYGATE_API_KEY')) {
            return [];
        }

        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setCallToActionText($this->l('Pay with Crypto (USDT, BTC, TON…)'))
            ->setAction($this->context->link->getModuleLink($this->name, 'redirect', [], true))
            ->setAdditionalInformation($this->l('You will be redirected to a secure checkout to choose your coin and network.'));

        return [$option];
    }

    public function hookDisplayPaymentReturn($params)
    {
        if (!$this->active) {
            return '';
        }
        return $this->l('Thank you. Your crypto payment is being confirmed on-chain; your order will update automatically.');
    }
}
