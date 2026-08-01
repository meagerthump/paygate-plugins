<?php
/*======================================================================*\
|| #################################################################### ||
|| # Paygate crypto payment method for vBulletin 5.x (Connect)        # ||
|| # https://paygate.love                                             # ||
|| #                                                                  # ||
|| # Install to:  core/includes/paymentapi/class_paygate.php          # ||
|| # vB5 inherited the vB4 paymentapi subsystem into core/: same      # ||
|| # vB_PaidSubscriptionMethod base class, same verify_payment()/     # ||
|| # generate_form_html() contract, entry point core/payment_gateway.php ||
|| # (verified against the vB5-derived class_stripe.php).             # ||
|| #################################################################### ||
\*======================================================================*/

if (!isset($GLOBALS['vbulletin']->db))
{
	exit;
}

/**
 * Paygate crypto payments for vBulletin 5.
 *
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
	public $supports_recurring = false;

	/**
	 * Return the configured API base URL without a trailing slash.
	 *
	 * @return string
	 */
	private function paygateBaseUrl()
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
	 * Forum frontend URL (bburl option), used to build callback/return URLs.
	 *
	 * @return string
	 */
	private function forumUrl()
	{
		// vB5 core: canonical option access
		if (class_exists('vB', false))
		{
			$bburl = vB::getDatastore()->getOption('bburl');
			if (!empty($bburl))
			{
				return rtrim($bburl, '/');
			}
		}
		// legacy registry fallback
		if (isset($this->registry->options['bburl']))
		{
			return rtrim($this->registry->options['bburl'], '/');
		}
		return '';
	}

	/**
	 * Perform a JSON POST against the Paygate API.
	 *
	 * @param  string $path  e.g. '/v1/checkouts'
	 * @param  array  $body  request payload
	 *
	 * @return array|false   decoded JSON response, or false on failure
	 */
	private function paygateApiPost($path, $body)
	{
		if (!function_exists('curl_init'))
		{
			return false;
		}

		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $this->paygateBaseUrl() . $path);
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
		curl_setopt($ch, CURLOPT_USERAGENT, 'vBulletin5-Paygate/1.0 via cURL/PHP');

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
	 * Perform verification of the payment; called by core/payment_gateway.php
	 * when Paygate POSTs the signed webhook
	 * (core/payment_gateway.php?method=paygate).
	 *
	 * Contract (unchanged since vB4, confirmed in the vB5 stripe class):
	 *   - $this->transaction_id  (Paygate invoice id; the paymenttransaction
	 *     table then bounces duplicate webhooks)
	 *   - $this->paymentinfo     (row from paymentinfo, found via hash)
	 *   - $this->type            1 = valid payment, 2 = reversal
	 *
	 * @return bool Whether the payment is valid
	 */
	public function verify_payment()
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
		// rejected against `paymenttransaction`.
		$this->transaction_id = $invoice_id;

		// order_id carries the vBulletin paymentinfo hash we sent at checkout.
		// The legacy registry DB layer is still what the stock vB5 payment
		// classes use inside verify_payment().
		$this->paymentinfo = $this->registry->db->query_first("
			SELECT paymentinfo.*, user.username
			FROM " . TABLE_PREFIX . "paymentinfo AS paymentinfo
			INNER JOIN " . TABLE_PREFIX . "user AS user USING (userid)
			WHERE hash = '" . $this->registry->db->escape_string($order_id) . "'
		");

		if (empty($this->paymentinfo))
		{
			$this->error_code = 'payment_not_found';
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
				// payment valid -> subscription gets activated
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
	public function test()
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
		curl_setopt($ch, CURLOPT_URL, $this->paygateBaseUrl() . '/');
		curl_setopt($ch, CURLOPT_NOBODY, true);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 15);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_USERAGENT, 'vBulletin5-Paygate/1.0 via cURL/PHP');
		$ok = (curl_exec($ch) !== false);
		curl_close($ch);

		return $ok;
	}

	/**
	 * Generates the payment "form" for the subscription order page.
	 *
	 * Creates a hosted checkout on Paygate and redirects the member to it —
	 * the same redirect pattern the stock vB5 Stripe Checkout class uses
	 * ($form['action'] = hosted URL, $form['method'] = 'get').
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
	public function generate_form_html($hash, $cost, $currency, $subinfo, $userinfo, $timeinfo)
	{
		$bburl = $this->forumUrl();

		$response = $this->paygateApiPost('/v1/checkouts', array(
			'amount'         => number_format((float) $cost, 2, '.', ''),
			'quote_currency' => strtoupper($currency),
			'order_id'       => $hash,
			// vB5: the legacy gateway endpoint lives inside /core
			'callback_url'   => $bburl . '/core/payment_gateway.php?method=paygate',
			'success_url'    => $bburl . '/settings/subscriptions'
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
			$form['action'] = $bburl . '/settings/subscriptions';
			$form['method'] = 'get';
			$form['hiddenfields'] = '<!-- paygate: failed to create checkout, check api_key / base_url -->';
		}

		return $form;
	}
}
