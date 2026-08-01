<?php
/**
 * Paygate webhook controller — the source of truth for payment completion.
 * Verifies the HMAC-SHA256 X-Signature header before touching any order.
 */
class PaygateWebhookModuleFrontController extends ModuleFrontController
{
    /** Guest-accessible, no auth/customer required. */
    public $auth = false;
    public $ssl = true;

    public function postProcess()
    {
        $raw = Tools::file_get_contents('php://input');
        $secret = trim((string) Configuration::get('PAYGATE_API_SECRET'));
        $sig = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';

        if ($secret === '' || $sig === '' || !$raw) {
            $this->respond(401, 'invalid');
        }

        $expected = hash_hmac('sha256', $raw, $secret);
        if (!hash_equals($expected, $sig)) {
            PrestaShopLogger::addLog('Paygate webhook: bad signature', 2);
            $this->respond(401, 'invalid signature');
        }

        $payload = json_decode($raw, true);
        $invoice = (isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : null;
        if (!$invoice || empty($invoice['order_id'])) {
            $this->respond(200, 'ignored');
        }

        $order = new Order((int) $invoice['order_id']);
        if (!Validate::isLoadedObject($order)) {
            $this->respond(200, 'order not found');
        }

        $status = isset($invoice['status']) ? (string) $invoice['status'] : '';
        $paidState = (int) Configuration::get('PS_OS_PAYMENT');
        // History-based paid check: never downgrade an order that was ever paid,
        // even if an admin has since moved it to another state.
        $hasBeenPaid = (bool) $order->hasBeenPaid();
        $success = ['paid', 'overpaid', 'settled'];

        if (in_array($status, $success, true)) {
            // Idempotent: only accept once.
            if (!$hasBeenPaid) {
                $order->setCurrentState($paidState);
            }
        } elseif ($status === 'underpaid') {
            // Leave the order in its current state; flag for manual review via a private note.
            $this->addPrivateOrderNote($order, 'Paygate: underpaid — manual review');
        } elseif (in_array($status, ['expired', 'cancelled', 'canceled'], true)) {
            if (!$hasBeenPaid) {
                $order->setCurrentState((int) Configuration::get('PS_OS_CANCELED'));
            }
        }

        $this->respond(200, 'ok');
    }

    /** Attach a private (staff-only) message to the order so admins see it. */
    private function addPrivateOrderNote($order, $text)
    {
        $msg = new Message();
        $msg->id_order = (int) $order->id;
        $msg->message = $text;
        $msg->private = 1;
        $msg->add();
    }

    private function respond($code, $message)
    {
        http_response_code($code);
        header('Content-Type: text/plain');
        echo $message;
        exit;
    }
}
