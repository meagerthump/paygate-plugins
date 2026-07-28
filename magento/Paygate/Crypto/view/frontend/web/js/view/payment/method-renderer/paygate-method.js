/**
 * Paygate offsite-redirect method renderer. On "Place Order", Magento places the
 * order, then we send the customer to our redirect controller, which opens the
 * hosted Paygate checkout.
 */
define(
    [
        'Magento_Checkout/js/view/payment/default',
        'mage/url'
    ],
    function (Component, url) {
        'use strict';

        return Component.extend({
            defaults: {
                template: 'Magento_Checkout/payment/default'
            },

            afterPlaceOrder: function () {
                window.location.replace(url.build('paygate/redirect'));
            }
        });
    }
);
