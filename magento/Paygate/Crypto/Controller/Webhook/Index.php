<?php
/**
 * Paygate webhook — the source of truth for payment completion.
 * Verifies the HMAC-SHA256 X-Signature header before touching any order.
 */
namespace Paygate\Crypto\Controller\Webhook;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Framework\DB\Transaction;
use Psr\Log\LoggerInterface;

class Index extends Action implements CsrfAwareActionInterface
{
    /** @var ScopeConfigInterface */
    private $scopeConfig;
    /** @var OrderFactory */
    private $orderFactory;
    /** @var InvoiceService */
    private $invoiceService;
    /** @var Transaction */
    private $transaction;
    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        Context $context,
        ScopeConfigInterface $scopeConfig,
        OrderFactory $orderFactory,
        InvoiceService $invoiceService,
        Transaction $transaction,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->scopeConfig = $scopeConfig;
        $this->orderFactory = $orderFactory;
        $this->invoiceService = $invoiceService;
        $this->transaction = $transaction;
        $this->logger = $logger;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true; // signature is verified in execute()
    }

    public function execute()
    {
        $raw = file_get_contents('php://input');
        $secret = trim((string) $this->scopeConfig->getValue('payment/paygate/api_secret', ScopeInterface::SCOPE_STORE));
        /** @var HttpRequest $request */
        $request = $this->getRequest();
        $sig = trim((string) $request->getHeader('X-Signature'));

        if ($secret === '' || $sig === '' || !$raw) {
            return $this->raw(401, 'invalid');
        }

        $expected = hash_hmac('sha256', $raw, $secret);
        if (!hash_equals($expected, $sig)) {
            $this->logger->warning('Paygate webhook: bad signature.');
            return $this->raw(401, 'invalid signature');
        }

        $payload = json_decode($raw, true);
        $invoice = (isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : null;
        if (!$invoice || empty($invoice['order_id'])) {
            return $this->raw(200, 'ignored');
        }

        $order = $this->orderFactory->create()->loadByIncrementId((string) $invoice['order_id']);
        if (!$order->getId()) {
            return $this->raw(200, 'order not found');
        }

        $status = isset($invoice['status']) ? (string) $invoice['status'] : '';
        $invoiceId = isset($invoice['id']) ? preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $invoice['id']) : '';
        $success = ['paid', 'overpaid', 'settled'];

        try {
            if (in_array($status, $success, true)) {
                $this->markPaid($order, $status, $invoiceId);
            } elseif ($status === 'underpaid') {
                if (!$order->hasInvoices()) {
                    $order->hold();
                    $order->addCommentToStatusHistory(__('Paygate: crypto payment underpaid — manual review required.'));
                    $order->save();
                }
            } elseif (in_array($status, ['expired', 'cancelled', 'canceled'], true)) {
                if ($order->canCancel()) {
                    $order->cancel();
                    $order->addCommentToStatusHistory(__('Paygate: crypto invoice %1.', $status));
                    $order->save();
                }
            }
        } catch (\Exception $e) {
            $this->logger->error('Paygate webhook error: ' . $e->getMessage());
            return $this->raw(200, 'error handled');
        }

        return $this->raw(200, 'ok');
    }

    /** Create an offline invoice and mark the order processing (idempotent). */
    private function markPaid($order, $status, $invoiceId)
    {
        if (!$order->canInvoice()) {
            return; // already invoiced — idempotent no-op
        }
        $invoice = $this->invoiceService->prepareInvoice($order);
        $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE);
        $invoice->setTransactionId($invoiceId);
        $invoice->register();

        $tx = $this->transaction->addObject($invoice)->addObject($invoice->getOrder());
        $tx->save();

        $order->addCommentToStatusHistory(__('Paygate crypto payment %1 (invoice %2).', $status, $invoiceId));
        $order->save();
    }

    private function raw($code, $message)
    {
        /** @var \Magento\Framework\Controller\Result\Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        $result->setHttpResponseCode($code);
        $result->setHeader('Content-Type', 'text/plain');
        $result->setContents($message);
        return $result;
    }
}
