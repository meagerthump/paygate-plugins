<?php
// Heading
$_['heading_title']          = 'Paygate — Crypto Payments';

// Text
$_['text_extension']         = 'Extensions';
$_['text_success']           = 'Success: You have modified Paygate payment settings!';
$_['text_edit']              = 'Edit Paygate';
$_['text_paygate']           = 'Accept non-custodial crypto payments (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins) via Paygate. The customer is redirected to a hosted checkout to pick a coin and network; payment is confirmed by a signed webhook.';
$_['text_none']              = '--- None ---';
$_['text_webhook']           = 'Webhook URL (set automatically; sent as callback_url on every checkout)';
$_['text_home']              = 'Home';
$_['text_enabled']           = 'Enabled';
$_['text_disabled']          = 'Disabled';
$_['button_save']            = 'Save';
$_['button_cancel']          = 'Back';

// Entry
$_['entry_status']           = 'Status';
$_['entry_api_key']          = 'API Key';
$_['entry_api_secret']       = 'API Secret';
$_['entry_base_url']         = 'API Base URL';
$_['entry_order_status']     = 'Awaiting-payment Status';
$_['entry_complete_status']  = 'Paid Status';
$_['entry_hold_status']      = 'Underpaid / Review Status';
$_['entry_cancel_status']    = 'Expired / Cancelled Status';
$_['entry_geo_zone']         = 'Geo Zone';
$_['entry_sort_order']       = 'Sort Order';

// Help
$_['help_api_key']           = 'Your Paygate API key (Paygate cabinet → Store → Settings).';
$_['help_api_secret']        = 'Your Paygate API secret — used to verify webhook signatures. Never share it.';
$_['help_base_url']          = 'Leave as https://paygate.love unless instructed otherwise.';

// Error
$_['error_permission']       = 'Warning: You do not have permission to modify Paygate payment!';
$_['error_api_key']          = 'API Key required when enabled!';
$_['error_api_secret']       = 'API Secret required when enabled!';
