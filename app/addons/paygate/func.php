<?php
/**
 * Paygate add-on install/uninstall — registers the "Paygate (crypto)" payment
 * processor so it appears in Administration → Payment methods.
 */

use Tygh\Registry;

if (!defined('BOOTSTRAP')) {
    die('Access denied');
}

function fn_paygate_install()
{
    $exists = db_get_field(
        "SELECT processor_id FROM ?:payment_processors WHERE processor_script = ?s",
        'paygate.php'
    );
    if (!$exists) {
        db_query(
            "INSERT INTO ?:payment_processors ?e",
            array(
                'processor' => 'Paygate (crypto)',
                'processor_script' => 'paygate.php',
                'processor_template' => 'views/orders/components/payments/cc_outside.tpl',
                'admin_template' => 'paygate.tpl',
                'callback' => 'Y',
                'type' => 'P',
            )
        );
    }
}

function fn_paygate_uninstall()
{
    db_query("DELETE FROM ?:payment_processors WHERE processor_script = ?s", 'paygate.php');
}
