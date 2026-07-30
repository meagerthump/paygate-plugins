<?php
/**
 * Opens a Paygate checkout for the just-placed order and redirects the customer to it.
 */
namespace Paygate\Crypto\Controller\Redirect;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

class Index extends Action
{
    /** @var CheckoutSession */
    private $checkoutSession;
    /** @var ScopeConfigInterface */
    private $scopeConfig;
    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        Context $context,
        CheckoutSession $checkoutSession,
        ScopeConfigInterface $scopeConfig,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
    }

    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order || !$order->getId()) {
            $this->messageManager->addErrorMessage(__('Your order could not be found.'));
            return $resultRedirect->setPath('checkout/cart');
        }

        $checkoutUrl = $this->createCheckout($order);

        if ($checkoutUrl) {
            // Mark awaiting payment; the webhook is the source of truth for completion.
            $order->addCommentToStatusHistory(__('Customer redirected to Paygate hosted checkout.'));
            $order->save();
            return $resultRedirect->setUrl($checkoutUrl);
        }

        // Restore the cart so the customer can retry.
        $this->checkoutSession->restoreQuote();
        $this->messageManager->addErrorMessage(__('Unable to start the crypto payment. Please try again.'));
        return $resultRedirect->setPath('checkout/cart');
    }

    private function cfg($field)
    {
        return $this->scopeConfig->getValue('payment/paygate/' . $field, ScopeInterface::SCOPE_STORE);
    }

    /** POST /v1/checkouts → checkout_url, or '' on failure. */
    private function createCheckout($order)
    {
        $apiKey = trim((string) $this->cfg('api_key'));
        if ($apiKey === '') {
            $this->logger->error('Paygate: API key not configured.');
            return '';
        }
        $base = rtrim(trim((string) $this->cfg('base_url')), '/');
        if ($base === '') {
            $base = 'https://paygate.love';
        }

        $body = json_encode([
            'amount' => number_format((float) $order->getGrandTotal(), 2, '.', ''),
            'quote_currency' => $order->getOrderCurrencyCode(),
            'order_id' => (string) $order->getIncrementId(),
            'callback_url' => $this->urlWebhook(),
            'success_url' => $this->_url->getUrl('checkout/onepage/success', ['_secure' => true]),
        ]);

        $ch = curl_init($base . '/v1/checkouts');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'X-Api-Key: ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $code < 200 || $code >= 300) {
            $this->logger->error('Paygate checkout HTTP ' . $code . ': ' . (string) $response);
            return '';
        }
        $data = json_decode($response, true);
        return (is_array($data) && !empty($data['checkout_url'])) ? (string) $data['checkout_url'] : '';
    }

    private function urlWebhook()
    {
        return $this->_url->getUrl('paygate/webhook', ['_secure' => true]);
    }
}
