<?php
/**
 * Payment plugin general description
 */
return array(
    'name'        => /*_wp*/('Paygate'),
    'description' => /*_wp*/('Cryptocurrency payments via Paygate (paygate.love)'),

    # plugin icon
    'icon'        => 'img/paygate16.png',

    # default payment gateway logo
    'logo'        => 'img/paygate.png',

    # plugin vendor ID
    'vendor'      => 'paygate',
    # plugin version
    'version'     => '1.0.1',
    'type'        => waPayment::TYPE_ONLINE,
);
