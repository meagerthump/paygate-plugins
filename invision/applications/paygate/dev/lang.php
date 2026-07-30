<?php

$lang = array(
	'__app_paygate'						=> 'Paygate Crypto Gateway',

	/* Gateway type name in AdminCP gateway selector */
	'gateway__Paygate'					=> 'Paygate (Crypto)',
	'gateway__Paygate_desc'				=> 'Accept cryptocurrency payments via Paygate hosted checkout.',

	/* Settings form */
	'paygate_api_key'					=> 'API Key',
	'paygate_api_key_desc'				=> 'Your Paygate merchant API key (X-Api-Key).',
	'paygate_api_secret'				=> 'API Secret',
	'paygate_api_secret_desc'			=> 'Used to verify webhook signatures (HMAC-SHA256).',
	'paygate_base_url'					=> 'API Base URL',
	'paygate_base_url_desc'				=> 'Paygate API base URL. Leave default unless instructed otherwise.',
	'paygate_webhook_url'				=> 'Webhook URL (configured automatically per checkout)',

	/* Errors */
	'paygate_invalid_settings'			=> 'Paygate gateway settings are invalid.',
	'paygate_missing_required_settings'	=> 'API Key and API Secret are required.',
	'paygate_base_url_https_required'	=> 'The API Base URL must use HTTPS.',
	'paygate_refunds_not_supported'		=> 'Refunds are not supported by the Paygate gateway. Refund the customer manually in crypto.',

	/* Module */
	'module__paygate_webhook'			=> 'Paygate Webhook',
	'menutab__paygate'					=> 'Paygate',
);
