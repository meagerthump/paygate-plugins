<?php
/**
 * Paygate — crypto payments for OpenCart 3.x (catalog).
 *
 * Thin adapter over Paygate's hosted-checkout HTTP API:
 *   1. confirm()  → POST /v1/checkouts, redirect the customer to checkout_url
 *   2. callback() → verify the HMAC-SHA256 X-Signature webhook and set the order status
 * The plugin never holds funds or keys beyond the merchant's own API credentials.
 */
class ControllerExtensionPaymentPaygate extends Controller {

	/** Checkout confirm button shown on the last checkout step. */
	public function index() {
		$this->load->language('extension/payment/paygate');
		$data['button_confirm'] = $this->language->get('button_confirm');
		$data['text_confirm']   = $this->language->get('text_confirm');
		$data['action']         = $this->url->link('extension/payment/paygate/confirm', '', true);
		return $this->load->view('extension/payment/paygate', $data);
	}

	/** Create a Paygate checkout for the current order and return its redirect URL. */
	public function confirm() {
		$this->load->language('extension/payment/paygate');
		$json = array();

		if (!isset($this->session->data['order_id']) || (empty($this->session->data['payment_method']['code']) || $this->session->data['payment_method']['code'] !== 'paygate')) {
			$json['error'] = $this->language->get('error_checkout');
		} else {
			$this->load->model('checkout/order');
			$order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

			if (!$order_info) {
				$json['error'] = $this->language->get('error_checkout');
			} else {
				$checkout = $this->createCheckout($order_info);

				if (!empty($checkout['checkout_url'])) {
					// Move the order to the configured awaiting-payment status.
					$this->model_checkout_order->addOrderHistory(
						$this->session->data['order_id'],
						(int) $this->config->get('payment_paygate_order_status_id'),
						'Awaiting crypto payment via Paygate.',
						false
					);
					$json['redirect'] = $checkout['checkout_url'];
				} else {
					$json['error'] = $this->language->get('error_checkout');
				}
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/** POST /v1/checkouts. Returns the decoded response array or array() on failure. */
	private function createCheckout($order_info) {
		$api_key = trim((string) $this->config->get('payment_paygate_api_key'));
		if ($api_key === '') {
			return array();
		}
		$base = rtrim(trim((string) $this->config->get('payment_paygate_base_url')), '/');
		if ($base === '') {
			$base = 'https://paygate.love';
		}

		// Charge the customer in the currency they saw (order currency), 2 decimals.
		$amount = number_format($order_info['total'] * $order_info['currency_value'], 2, '.', '');

		$body = json_encode(array(
			'amount'         => (string) $amount,
			'quote_currency' => $order_info['currency_code'],
			'order_id'       => (string) $order_info['order_id'],
			'callback_url'   => HTTPS_SERVER . 'index.php?route=extension/payment/paygate/callback',
			'success_url'    => $this->url->link('checkout/success', '', true),
		));

		$ch = curl_init($base . '/v1/checkouts');
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		curl_setopt($ch, CURLOPT_HTTPHEADER, array(
			'X-Api-Key: ' . $api_key,
			'Content-Type: application/json',
			'Accept: application/json',
		));
		curl_setopt($ch, CURLOPT_TIMEOUT, 30);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		$response = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($response === false || $code < 200 || $code >= 300) {
			$this->log('Checkout HTTP ' . $code . ': ' . (string) $response);
			return array();
		}
		$data = json_decode($response, true);
		return is_array($data) ? $data : array();
	}

	/** Paygate webhook — the source of truth for payment completion. */
	public function callback() {
		$raw    = file_get_contents('php://input');
		$secret = trim((string) $this->config->get('payment_paygate_api_secret'));
		$sig    = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';

		if ($secret === '' || $sig === '' || $raw === '') {
			return $this->respond(401, 'invalid');
		}
		$expected = hash_hmac('sha256', $raw, $secret);
		if (!hash_equals($expected, $sig)) {
			$this->log('Webhook rejected: bad signature.');
			return $this->respond(401, 'invalid signature');
		}

		$payload = json_decode($raw, true);
		$invoice = (isset($payload['invoice']) && is_array($payload['invoice'])) ? $payload['invoice'] : null;
		if (!$invoice || empty($invoice['order_id'])) {
			return $this->respond(200, 'ignored');
		}

		$order_id = (int) $invoice['order_id'];
		$this->load->model('checkout/order');
		$order_info = $this->model_checkout_order->getOrder($order_id);
		if (!$order_info) {
			return $this->respond(200, 'order not found');
		}

		$status     = isset($invoice['status']) ? (string) $invoice['status'] : '';
		$invoice_id = isset($invoice['id']) ? preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $invoice['id']) : '';
		$current    = (int) $order_info['order_status_id'];
		$complete   = (int) $this->config->get('payment_paygate_complete_status_id');
		$hold       = (int) $this->config->get('payment_paygate_hold_status_id');
		$cancel     = (int) $this->config->get('payment_paygate_cancel_status_id');
		$initial    = (int) $this->config->get('payment_paygate_order_status_id');
		$success    = array('paid', 'overpaid', 'settled');

		// Never downgrade: check the full status history for the paid status,
		// not just the current status (an admin may have moved the order on).
		$history  = $this->db->query("SELECT order_status_id FROM `" . DB_PREFIX . "order_history` WHERE order_id = '" . (int) $order_id . "'");
		$was_paid = false;
		foreach ($history->rows as $row) {
			if ((int) $row['order_status_id'] === $complete) {
				$was_paid = true;
				break;
			}
		}

		if (in_array($status, $success, true)) {
			// Idempotent: only advance if never marked paid before.
			if (!$was_paid) {
				$this->model_checkout_order->addOrderHistory($order_id, $complete, 'Paygate crypto payment ' . $status . ' (invoice ' . $invoice_id . ').', true);
			}
		} elseif ($status === 'underpaid') {
			if (!$was_paid && $current !== $complete) {
				$this->model_checkout_order->addOrderHistory($order_id, $hold, 'Paygate: crypto payment underpaid — manual review required.', false);
			}
		} elseif (in_array($status, array('expired', 'cancelled', 'canceled'), true)) {
			// Only cancel orders still awaiting payment; never touch paid/processed ones.
			if (!$was_paid && $current === $initial) {
				$this->model_checkout_order->addOrderHistory($order_id, $cancel, 'Paygate: crypto invoice ' . $status . '.', false);
			}
		}

		return $this->respond(200, 'ok');
	}

	private function respond($code, $message) {
		http_response_code($code);
		$this->response->addHeader('Content-Type: text/plain');
		$this->response->setOutput($message);
	}

	private function log($message) {
		$log = new Log('paygate.log');
		$log->write($message);
	}
}
