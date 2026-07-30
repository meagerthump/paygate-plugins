<?php
/**
 * Paygate plugin settings.
 */
return array(
    'api_key'    => array(
        'value'        => '',
        'title'        => /*_wp*/('API key'),
        'description'  => /*_wp*/('Your Paygate API key (merchant dashboard → API)'),
        'control_type' => waHtmlControl::INPUT,
    ),
    'api_secret' => array(
        'value'        => '',
        'title'        => /*_wp*/('Webhook secret'),
        'description'  => /*_wp*/('Secret used to verify HMAC-SHA256 webhook signatures'),
        'control_type' => waHtmlControl::PASSWORD,
    ),
    'base_url'   => array(
        'value'        => 'https://paygate.love',
        'title'        => /*_wp*/('API base URL'),
        'description'  => /*_wp*/('Paygate API base URL. Leave default unless self-hosting'),
        'control_type' => waHtmlControl::INPUT,
    ),
);
