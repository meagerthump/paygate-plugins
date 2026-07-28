/**
 * Registers the Paygate payment method with Magento checkout.
 */
define(
    [
        'uiComponent',
        'Magento_Checkout/js/model/payment/renderer-list'
    ],
    function (Component, rendererList) {
        'use strict';

        rendererList.push({
            type: 'paygate',
            component: 'Paygate_Crypto/js/view/payment/method-renderer/paygate-method'
        });

        return Component.extend({});
    }
);
