<?php
/*======================================================================*\
|| #################################################################### ||
|| # Paygate crypto payment method for vBulletin 4.2.x                # ||
|| # https://paygate.love                                             # ||
|| #                                                                  # ||
|| # Install to:  includes/paymentapi/class_paygate.php               # ||
|| # Structure mirrors the stock vB4 payment API classes              # ||
|| # (class_paypal.php et al.): vB_PaidSubscriptionMethod subclass    # ||
|| # with generate_form_html() / verify_payment() / test().          # ||
|| #################################################################### ||
\*======================================================================*/

if (!isset($GLOBALS['vbulletin']->db))
{
	exit;
}

/**
 * Paygate crypto payments.
 *
 * Class that provides payment verification and form generation functions.
 * The classname suffix ("paygate") MUST match the `classname` column of the
 * row inserted into the `paymentapi` table (see install.sql).
 */
class vB_PaidSubscriptionMethod_paygate extends vB_PaidSubscriptionMethod
{
	/**
	 * Paygate invoices are one-shot; no recurring billing agreements.
	 *
	 * @var bool
	 */
	var $supports_recurring = false;

	/**
	 * Return the configured API base URL without a trailing slash.
	 *
	 * @return string
	 */
	function paygate_base_url()
	{
		$base = '';
		if (!empty($this->settings['base_url']))
		{
			$base = trim($this->settings['base_url']);
		}
		if ($base === '')
		{
			$base = 'https://paygate.love';
		}
		return rtrim($base, '/');
	}

	/**
	 * Perform a JSON POST against the Paygate API.
	 *
	 * @param  string $path  e.g. '/v1/checkouts'
	 * @param  array  $body  request payload
	 *
	 * @return array|false   decoded JSON response, or false on failure
	 */
	function paygate_api_post($path, $body)
	{
		if (!function_exists('curl_init'))
		{
			return false;
		}

		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $this->paygate_base_url() . $path);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
		curl_setopt($ch, CURLOPT_HTTPHEADER, array(
			'Content-Type: application/json',
			'X-Api-Key: ' . (isset($this->settings['api_key']) ? trim($this->settings['api_key']) : '')
		));
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 20);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_USERAGENT, 'vBulletin-Paygate/1.0 via cURL/PHP');

		$raw = curl_exec($ch);
		$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($raw === false OR $http < 200 OR $http >= 300)
		{
			return false;
		}

		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : false;
	}

	/**
	 * Perform verification of the payment; called by payment_gateway.php
	 * when Paygate POSTs the signed webhook
	 * (payment_gateway.php?method=paygate).
	 *
	 * Contract (same as the stock classes):
	 *   - set $this->transaction_id  (Paygate invoice id; vBulletin's
	 *     paymenttransaction table then bounces duplicate webhooks)
	 *   - set $this->paymentinfo     (row from paymentinfo, found via hash)
	 *   - set $this->type            1 = valid payment, 2 = reversal
	 *   - return (bool) whether the notification was processed
	 *
	 * @return bool Whether the payment is valid
	 */
	function verify_payment()
	{
		$raw = file_get_contents('php://input');
		$signature = isset($_SERVER['HTTP_X_SIGNATURE']) ? trim($_SERVER['HTTP_X_SIGNATURE']) : '';
		$secret = isset($this->settings['api_secret']) ? trim($this->settings['api_secret']) : '';

		if ($raw === '' OR $raw === false OR $signature === '' OR $secret === '')
		{
			$this->error_code = 'missing_signature_or_body';
			return false;
		}

		// HMAC-SHA256 of the *raw* request body, hex, constant-time compare
		$expected = hash_hmac('sha256', $raw, $secret);
		if (!hash_equals($expected, strtolower($signature)))
		{
			$this->error_code = 'invalid_signature';
			return false;
		}

		$payload = json_decode($raw, true);
		if (!is_array($payload) OR empty($payload['invoice']) OR !is_array($payload['invoice']))
		{
			$this->error_code = 'malformed_payload';
			return false;
		}

		$invoice = $payload['invoice'];
		$invoice_id = isset($invoice['id']) ? (string) $invoice['id'] : '';
		$order_id = isset($invoice['order_id']) ? (string) $invoice['order_id'] : '';
		$status = isset($invoice['status']) ? strtolower((string) $invoice['status']) : '';

		if ($invoice_id === '' OR $order_id === '' OR $status === '')
		{
			$this->error_code = 'malformed_payload';
			return false;
		}

		// Invoice id doubles as the transaction id -> duplicate webhooks are
		// rejected by payment_gateway.php against `paymenttransaction`.
		$this->transaction_id = $invoice_id;

		// order_id carries the vBulletin paymentinfo hash we sent at checkout
		$this->paymentinfo = $this->registry->db->query_first("
			SELECT paymentinfo.*, user.username
			FROM " . TABLE_PREFIX . "paymentinfo AS paymentinfo
			INNER JOIN " . TABLE_PREFIX . "user AS user USING (userid)
			WHERE hash = '" . $this->registry->db->escape_string($order_id) . "'
		");

		if (empty($this->paymentinfo))
		{
			$this->error_code = 'invalid_subscriptionid';
			return false;
		}

		// Currency reported by Paygate (quote currency of the invoice)
		$invoice_currency = '';
		if (!empty($invoice['quote_currency']))
		{
			$invoice_currency = strtolower((string) $invoice['quote_currency']);
		}
		else if (!empty($invoice['currency']))
		{
			$invoice_currency = strtolower((string) $invoice['currency']);
		}

		// Verify the invoice amount/currency against the configured
		// subscription cost (same check as the stock PayPal class).
		$subscription = $this->registry->db->query_first("
			SELECT cost
			FROM " . TABLE_PREFIX . "subscription
			WHERE subscriptionid = " . intval($this->paymentinfo['subscriptionid']) . "
		");
		$costs = !empty($subscription['cost']) ? unserialize($subscription['cost']) : false;
		$expected_cost = (is_array($costs) AND isset($costs["{$this->paymentinfo['subscriptionsubid']}"]['cost'][strtoupper($invoice_currency)]))
			? floatval($costs["{$this->paymentinfo['subscriptionsubid']}"]['cost'][strtoupper($invoice_currency)])
			: false;

		$amount_expected = isset($invoice['amount_expected']) ? floatval($invoice['amount_expected']) : false;

		if ($expected_cost === false OR $amount_expected === false
			OR number_format($amount_expected, 2, '.', '') !== number_format($expected_cost, 2, '.', ''))
		{
			$this->error_code = 'invalid_payment_amount';
			return false;
		}

		// Amount/currency for the transaction log + admin notification email.
		if (isset($invoice['amount_received']))
		{
			$this->paymentinfo['amount'] = floatval($invoice['amount_received']);
		}
		else
		{
			$this->paymentinfo['amount'] = $amount_expected;
		}
		if ($invoice_currency !== '')
		{
			$this->paymentinfo['currency'] = $invoice_currency;
		}

		switch ($status)
		{
			case 'paid':
			case 'overpaid':
			case 'settled':
				// payment valid -> payment_gateway.php activates the subscription
				$this->type = 1;
				break;

			case 'underpaid':
			case 'expired':
			case 'cancelled':
			case 'canceled':
				// terminal but not paid: do NOT activate, and do NOT treat as
				// a reversal (type 2) -- nothing was ever granted
				$this->error_code = 'payment_not_completed_' . $status;
				return false;

			default:
				$this->error_code = 'unhandled_payment_status';
				return false;
		}

		return ($this->type > 0);
	}

	/**
	 * Test that required settings are available and that the Paygate API is
	 * reachable. Called from AdminCP.
	 *
	 * @return bool
	 */
	function test()
	{
		if (empty($this->settings['api_key']) OR empty($this->settings['api_secret']))
		{
			return false;
		}
		if (!function_exists('curl_init'))
		{
			return false;
		}

		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $this->paygate_base_url() . '/');
		curl_setopt($ch, CURLOPT_NOBODY, true);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 15);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_USERAGENT, 'vBulletin-Paygate/1.0 via cURL/PHP');
		$ok = (curl_exec($ch) !== false);
		curl_close($ch);

		return $ok;
	}

	/**
	 * Generates the payment "form" for the subscription order page.
	 *
	 * Creates a hosted checkout on Paygate and redirects the member to it
	 * (same redirect-form pattern as the Stripe Checkout payment class:
	 * $form['action'] = hosted URL, $form['method'] = 'get').
	 *
	 * @param string $hash     vBulletin paymentinfo hash for this order
	 * @param string $cost     cost of this payment
	 * @param string $currency currency of this payment
	 * @param array  $subinfo  subscription being purchased
	 * @param array  $userinfo purchasing user
	 * @param array  $timeinfo cost/time data for the chosen period
	 *
	 * @return array Compiled form information
	 */
	function generate_form_html($hash, $cost, $currency, $subinfo, $userinfo, $timeinfo)
	{
		$bburl = $this->registry->options['bburl'];

		$response = $this->paygate_api_post('/v1/checkouts', array(
			'amount'         => number_format((float) $cost, 2, '.', ''),
			'quote_currency' => strtoupper($currency),
			'order_id'       => $hash,
			'callback_url'   => $bburl . '/payment_gateway.php?method=paygate',
			'success_url'    => $bburl . '/payments.php'
		));

		$form = array();
		if (is_array($response) AND !empty($response['checkout_url']))
		{
			$form['action'] = $response['checkout_url'];
			// GET redirect to the hosted checkout page
			$form['method'] = 'get';
			$form['hiddenfields'] = '';
		}
		else
		{
			// Could not create a checkout; send the user back to the
			// subscription page rather than to a broken URL.
			$form['action'] = $bburl . '/payments.php';
			$form['method'] = 'get';
			$form['hiddenfields'] = '<!-- paygate: failed to create checkout, check api_key / base_url -->';
		}

		return $form;
	}
}
