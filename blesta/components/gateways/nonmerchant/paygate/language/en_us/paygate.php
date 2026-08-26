<?php
$lang['Paygate.name'] = 'Paygate — Crypto Payments';
$lang['Paygate.description'] = 'Accept non-custodial crypto payments (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins) via a hosted Paygate checkout. Payment completion is confirmed by a signed webhook.';

$lang['Paygate.api_key'] = 'API Key';
$lang['Paygate.api_key_note'] = 'Your Paygate API key (Paygate cabinet → Store → Settings).';
$lang['Paygate.api_secret'] = 'API Secret';
$lang['Paygate.api_secret_note'] = 'Used to verify webhook signatures. Never share it.';
$lang['Paygate.base_url'] = 'API Base URL';
$lang['Paygate.base_url_note'] = 'Leave as https://paygate.love unless instructed otherwise.';

$lang['Paygate.buildprocess.submit'] = 'Pay with Crypto';

$lang['Paygate.!error.api_key.empty'] = 'Please enter your Paygate API Key.';
$lang['Paygate.!error.api_secret.empty'] = 'Please enter your Paygate API Secret.';
$lang['Paygate.!error.checkout'] = 'Unable to start the crypto payment. Please try again.';
$lang['Paygate.!error.signature'] = 'The webhook signature could not be verified.';
$lang['Paygate.!error.base_url.valid'] = 'API Base URL must be a valid http(s) URL (or left as the default).';
