<?php
/**
 * Paygate — crypto payments for OpenCart 3.x (admin).
 *
 * Thin adapter over Paygate's hosted-checkout HTTP API. The customer is
 * redirected to a hosted checkout to pick a coin/network; payment completion
 * is confirmed by a signed webhook (source of truth).
 */
class ControllerExtensionPaymentPaygate extends Controller {
	private $error = array();

	public function index() {
		$this->load->language('extension/payment/paygate');
		$this->document->setTitle($this->language->get('heading_title'));
		$this->load->model('setting/setting');

		if (($this->request->server['REQUEST_METHOD'] == 'POST') && $this->validate()) {
			$this->model_setting_setting->editSetting('payment_paygate', $this->request->post);
			$this->session->data['success'] = $this->language->get('text_success');
			$this->response->redirect($this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment', true));
		}

		foreach (array('warning', 'api_key', 'api_secret') as $k) {
			$data['error_' . $k] = isset($this->error[$k]) ? $this->error[$k] : '';
		}

		$data['breadcrumbs'] = array();
		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true),
		);
		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment', true),
		);
		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/payment/paygate', 'user_token=' . $this->session->data['user_token'], true),
		);

		$data['action'] = $this->url->link('extension/payment/paygate', 'user_token=' . $this->session->data['user_token'], true);
		$data['cancel'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment', true);

		// Webhook URL the merchant can see (also sent automatically as callback_url).
		$data['webhook_url'] = HTTPS_CATALOG . 'index.php?route=extension/payment/paygate.callback';

		$fields = array(
			'payment_paygate_status'            => '',
			'payment_paygate_api_key'           => '',
			'payment_paygate_api_secret'        => '',
			'payment_paygate_base_url'          => 'https://paygate.love',
			'payment_paygate_order_status_id'   => 1,  // Pending
			'payment_paygate_complete_status_id'=> 2,  // Processing
			'payment_paygate_hold_status_id'    => 1,  // Pending (underpaid → review)
			'payment_paygate_cancel_status_id'  => 7,  // Cancelled
			'payment_paygate_geo_zone_id'       => 0,
			'payment_paygate_sort_order'        => 2,
		);
		foreach ($fields as $key => $default) {
			if (isset($this->request->post[$key])) {
				$data[$key] = $this->request->post[$key];
			} else {
				$val = $this->config->get($key);
				$data[$key] = ($val !== null && $val !== '') ? $val : $default;
			}
		}

		$this->load->model('localisation/order_status');
		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$this->load->model('localisation/geo_zone');
		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/payment/paygate', $data));
	}

	protected function validate() {
		if (!$this->user->hasPermission('modify', 'extension/payment/paygate')) {
			$this->error['warning'] = $this->language->get('error_permission');
		}
		if (!empty($this->request->post['payment_paygate_status'])) {
			if (empty($this->request->post['payment_paygate_api_key'])) {
				$this->error['api_key'] = $this->language->get('error_api_key');
			}
			if (empty($this->request->post['payment_paygate_api_secret'])) {
				$this->error['api_secret'] = $this->language->get('error_api_secret');
			}
		}
		return !$this->error;
	}

	public function install() {
		// Nothing to create — settings live in the standard settings table.
	}

	public function uninstall() {
		$this->load->model('setting/setting');
		$this->model_setting_setting->deleteSetting('payment_paygate');
	}
}
