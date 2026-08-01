<?php

namespace Drupal\paygate\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Provides the Paygate off-site redirect payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "paygate_offsite",
 *   label = "Paygate (Crypto)",
 *   display_label = "Pay with cryptocurrency",
 *   forms = {
 *     "offsite-payment" = "Drupal\paygate\PluginForm\OffsiteRedirect\PaymentOffsiteForm",
 *   },
 *   payment_method_types = {"credit_card"},
 *   requires_billing_information = FALSE,
 * )
 */
class Paygate extends OffsitePaymentGatewayBase {

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'api_key' => '',
      'api_secret' => '',
      'base_url' => 'https://paygate.love',
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    $form['api_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('API key'),
      '#description' => $this->t('The Paygate merchant API key. Sent as the X-Api-Key header when creating checkouts.'),
      '#default_value' => $this->configuration['api_key'],
      '#required' => TRUE,
    ];

    $form['api_secret'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Webhook secret'),
      '#description' => $this->t('The shared secret used to verify the X-Signature HMAC on incoming webhooks.'),
      '#default_value' => $this->configuration['api_secret'],
      '#required' => TRUE,
    ];

    $form['base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Base URL'),
      '#description' => $this->t('Paygate API base URL, without a trailing slash. Example: https://paygate.love'),
      '#default_value' => $this->configuration['base_url'],
      '#required' => TRUE,
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::submitConfigurationForm($form, $form_state);
    if (!$form_state->getErrors()) {
      $values = $form_state->getValue($form['#parents']);
      $this->configuration['api_key'] = trim($values['api_key']);
      $this->configuration['api_secret'] = trim($values['api_secret']);
      $this->configuration['base_url'] = rtrim(trim($values['base_url']), '/');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onReturn(OrderInterface $order, Request $request) {
    // Payment confirmation is authoritative via onNotify() (the webhook).
    // The customer may land here before the webhook has been processed, so we
    // do not create or complete a payment here. Commerce will place the order;
    // the payment appears once the signed webhook arrives.
    $this->messenger()->addStatus($this->t('Thank you. We are waiting for confirmation of your crypto payment. Your order will update automatically once the payment is confirmed on-chain.'));
  }

  /**
   * {@inheritdoc}
   */
  public function onNotify(Request $request) {
    $logger = $this->logger();

    // Verify the HMAC signature over the raw request body.
    $raw = $request->getContent();
    $signature = $request->headers->get('X-Signature', '');
    $secret = (string) $this->configuration['api_secret'];
    $expected = hash_hmac('sha256', $raw, $secret);
    if ($secret === '' || !is_string($signature) || $signature === '' || !hash_equals($expected, $signature)) {
      $logger->warning('Paygate webhook rejected: invalid signature.');
      return new Response('Invalid signature', 401);
    }

    $payload = json_decode($raw, TRUE);
    if (!is_array($payload) || empty($payload['invoice']) || !is_array($payload['invoice'])) {
      $logger->warning('Paygate webhook rejected: malformed payload.');
      return new Response('Bad request', 400);
    }

    $invoice = $payload['invoice'];
    $remote_id = isset($invoice['id']) ? (string) $invoice['id'] : '';
    $order_id = isset($invoice['order_id']) ? (string) $invoice['order_id'] : '';
    $status = isset($invoice['status']) ? (string) $invoice['status'] : '';
    if ($remote_id === '' || $order_id === '') {
      $logger->warning('Paygate webhook rejected: missing invoice id or order_id.');
      return new Response('Bad request', 400);
    }

    $order_storage = $this->entityTypeManager->getStorage('commerce_order');
    /** @var \Drupal\commerce_order\Entity\OrderInterface|null $order */
    $order = $order_storage->load($order_id);
    if (!$order) {
      $logger->warning('Paygate webhook: order @id not found.', ['@id' => $order_id]);
      return new Response('Order not found', 404);
    }
    // Only act on orders that actually use this payment gateway.
    if ($order->get('payment_gateway')->isEmpty()
      || $order->get('payment_gateway')->target_id !== $this->parentEntity->id()) {
      $logger->warning('Paygate webhook: order @id does not belong to this gateway.', ['@id' => $order_id]);
      return new Response('Order not found', 404);
    }

    $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');

    // Idempotency: if a payment for this remote invoice already exists in a
    // completed state, acknowledge and stop.
    $existing = $payment_storage->loadByProperties([
      'payment_gateway' => $this->parentEntity->id(),
      'remote_id' => $remote_id,
    ]);
    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = $existing ? reset($existing) : NULL;
    if ($payment && $payment->getState()->getId() === 'completed') {
      return new Response('OK', 200);
    }

    switch ($status) {
      case 'paid':
      case 'overpaid':
      case 'settled':
        if ($payment) {
          $payment->setState('completed');
          $payment->setRemoteState($status);
          $payment->save();
        }
        else {
          $payment = $payment_storage->create([
            'state' => 'completed',
            'amount' => $order->getTotalPrice() ?: $order->getBalance(),
            'payment_gateway' => $this->parentEntity->id(),
            'order_id' => $order->id(),
            'remote_id' => $remote_id,
            'remote_state' => $status,
          ]);
          $payment->save();
        }
        break;

      case 'underpaid':
        // Leave a visible trace for admins: record the remote state on the
        // payment (if one exists) in addition to the log entry.
        if ($payment) {
          $payment->setRemoteState($status);
          $payment->save();
        }
        $logger->warning('Paygate invoice @id for order @order is underpaid; manual review required, leaving order pending.', [
          '@id' => $remote_id,
          '@order' => $order_id,
        ]);
        break;

      case 'expired':
      case 'cancelled':
      case 'canceled':
        if ($payment) {
          $payment->setState('voided');
          $payment->setRemoteState($status);
          $payment->save();
        }
        break;

      default:
        $logger->notice('Paygate webhook: unhandled status "@status" for invoice @id.', [
          '@status' => $status,
          '@id' => $remote_id,
        ]);
    }

    return new Response('OK', 200);
  }

  /**
   * Returns the Paygate channel logger.
   */
  protected function logger() {
    return \Drupal::logger('paygate');
  }

  /**
   * Returns the messenger service.
   */
  protected function messenger() {
    return \Drupal::messenger();
  }

}
