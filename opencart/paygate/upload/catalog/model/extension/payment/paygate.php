<?php
/**
 * Paygate — crypto payments for OpenCart 3.x (catalog model).
 * Advertises the payment method when the order's geo-zone matches.
 */
class ModelExtensionPaymentPaygate extends Model {
	public function getMethod($address) {
		$this->load->language('extension/payment/paygate');

		$status = (bool) $this->config->get('payment_paygate_status');

		$geo_zone_id = (int) $this->config->get('payment_paygate_geo_zone_id');
		if ($status && $geo_zone_id > 0) {
			$query = $this->db->query(
				"SELECT * FROM `" . DB_PREFIX . "zone_to_geo_zone` WHERE `geo_zone_id` = '" . $geo_zone_id . "' AND `country_id` = '" . (int) $address['country_id'] . "' AND (`zone_id` = '" . (int) $address['zone_id'] . "' OR `zone_id` = '0')"
			);
			if (!$query->num_rows) {
				$status = false;
			}
		}

		if (!$status) {
			return array();
		}

		return array(
			'code'       => 'paygate',
			'title'      => $this->language->get('text_title'),
			'terms'      => '',
			'sort_order' => $this->config->get('payment_paygate_sort_order'),
		);
	}
}
