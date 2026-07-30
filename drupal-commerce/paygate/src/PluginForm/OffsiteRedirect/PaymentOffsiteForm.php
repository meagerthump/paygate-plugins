<?php

namespace Drupal\paygate\PluginForm\OffsiteRedirect;

use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm as BasePaymentOffsiteForm;
use Drupal\Core\Form\FormStateInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Builds the off-site redirect form for the Paygate gateway.
 *
 * Creates a checkout on the Paygate API and redirects the customer to the
 * returned hosted checkout URL (GET redirect).
 */
class PaymentOffsiteForm extends BasePaymentOffsiteForm {

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = $this->entity;
    /** @var \Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayInterface $plugin */
    $plugin = $payment->getPaymentGateway()->getPlugin();
    $config = $plugin->getConfiguration();
    $order = $payment->getOrder();

    $amount = $payment->getAmount();
    $body = [
      'amount' => number_format((float) $amount->getNumber(), 2, '.', ''),
      'quote_currency' => $amount->getCurrencyCode(),
      'order_id' => (string) $order->id(),
      'callback_url' => $plugin->getNotifyUrl()->toString(),
      'success_url' => $form['#return_url'],
      'cancel_url' => $form['#cancel_url'],
    ];

    $endpoint = rtrim($config['base_url'], '/') . '/v1/checkouts';

    try {
      $response = \Drupal::httpClient()->post($endpoint, [
        'headers' => [
          'X-Api-Key' => $config['api_key'],
          'Content-Type' => 'application/json',
          'Accept' => 'application/json',
        ],
        'json' => $body,
        'timeout' => 30,
      ]);
      $data = json_decode((string) $response->getBody(), TRUE);
    }
    catch (GuzzleException $e) {
      \Drupal::logger('paygate')->error('Paygate checkout creation failed: @message', ['@message' => $e->getMessage()]);
      throw PaymentGatewayException::createForPayment($payment, 'Could not contact the Paygate service. Please try again.');
    }

    if (!is_array($data) || empty($data['checkout_url'])) {
      \Drupal::logger('paygate')->error('Paygate checkout response missing checkout_url: @body', ['@body' => (string) $response->getBody()]);
      throw PaymentGatewayException::createForPayment($payment, 'Could not get the Paygate checkout URL.');
    }

    // Persist the remote invoice id on the order for later reference, if given.
    if (!empty($data['invoice']['id'])) {
      $order->setData('paygate', ['invoice_id' => (string) $data['invoice']['id']]);
      $order->save();
    }

    // GET redirect to the hosted checkout page.
    return $this->buildRedirectForm($form, $form_state, $data['checkout_url'], [], self::REDIRECT_GET);
  }

}
