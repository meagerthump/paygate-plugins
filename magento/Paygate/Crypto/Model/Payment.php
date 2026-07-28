<?php
/**
 * Paygate crypto payment method for Magento 2 — offsite redirect.
 * After the order is placed, the customer is redirected to a hosted Paygate
 * checkout; payment completion is confirmed by a signed webhook.
 */
namespace Paygate\Crypto\Model;

class Payment extends \Magento\Payment\Model\Method\AbstractMethod
{
    const CODE = 'paygate';

    /** @var string */
    protected $_code = self::CODE;

    /** @var bool */
    protected $_isGateway = true;

    /** @var bool */
    protected $_isInitializeNeeded = true;

    /** @var bool */
    protected $_canUseInternal = false;

    /** @var bool */
    protected $_canUseCheckout = true;

    /** @var bool */
    protected $_canRefund = false;

    /** @var bool */
    protected $_canCapture = false;

    /** @var \Magento\Framework\UrlInterface */
    private $urlBuilder;

    public function __construct(
        \Magento\Framework\Model\Context $context,
        \Magento\Framework\Registry $registry,
        \Magento\Framework\Api\ExtensionAttributesFactory $extensionFactory,
        \Magento\Framework\Api\AttributeValueFactory $customAttributeFactory,
        \Magento\Payment\Helper\Data $paymentData,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Payment\Model\Method\Logger $logger,
        \Magento\Framework\UrlInterface $urlBuilder,
        \Magento\Framework\Model\ResourceModel\AbstractResource $resource = null,
        \Magento\Framework\Data\Collection\AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $paymentData,
            $scopeConfig,
            $logger,
            $resource,
            $resourceCollection,
            $data
        );
        $this->urlBuilder = $urlBuilder;
    }

    /**
     * Keep the order awaiting payment until the webhook confirms it.
     *
     * @param string $paymentAction
     * @param object $stateObject
     * @return $this
     */
    public function initialize($paymentAction, $stateObject)
    {
        $status = $this->getConfigData('order_status');
        $stateObject->setState(\Magento\Sales\Model\Order::STATE_PENDING_PAYMENT);
        $stateObject->setStatus($status ?: 'pending_payment');
        $stateObject->setIsNotified(false);
        return $this;
    }

    /**
     * After placeOrder, Magento sends the customer here to open the hosted checkout.
     *
     * @return string
     */
    public function getOrderPlaceRedirectUrl()
    {
        return $this->urlBuilder->getUrl('paygate/redirect', ['_secure' => true]);
    }
}
