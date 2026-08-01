<?php
/**
 * @brief   Paygate webhook controller (front, no session/CSRF requirements)
 * @package Invision Community
 *
 * Pattern follows real third-party IPS4 Commerce gateways:
 * a front module controller reading php://input and answering
 * via \IPS\Output::i()->sendOutput().
 */

namespace IPS\paygate\modules\front\webhook;

/* To prevent PHP errors (extending class does not exist) revealing path */
if ( !\defined( '\IPS\SUITE_UNIQUE_KEY' ) )
{
    header( ( isset( $_SERVER['SERVER_PROTOCOL'] ) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.0' ) . ' 403 Forbidden' );
    exit;
}

/**
 * Paygate webhook controller
 */
class _webhook extends \IPS\Dispatcher\Controller
{
    /**
     * Process incoming Paygate webhook.
     *
     * Body: raw JSON {"invoice":{"id":"...","order_id":"<ips txn id>","status":"..."}}
     * Auth: X-Signature = hex hmac_sha256(rawBody, api_secret)
     *
     * @return void
     */
    protected function manage()
    {
        $body = @\file_get_contents( 'php://input' );
        if ( !\is_string( $body ) || $body === '' )
        {
            \IPS\Output::i()->sendOutput( 'EMPTY_BODY', 400 );
            return;
        }

        /* --- Signature check BEFORE trusting anything in the payload --- */
        $signature = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? \trim( (string) $_SERVER['HTTP_X_SIGNATURE'] ) : '';
        if ( $signature === '' || !$this->verifySignature( $body, $signature ) )
        {
            \IPS\Output::i()->sendOutput( 'INVALID_SIGNATURE', 401 );
            return;
        }

        $payload = \json_decode( $body, TRUE );
        if ( !\is_array( $payload ) || !isset( $payload['invoice'] ) || !\is_array( $payload['invoice'] ) )
        {
            \IPS\Output::i()->sendOutput( 'INVALID_PAYLOAD', 400 );
            return;
        }

        $invoice = $payload['invoice'];
        $status = isset( $invoice['status'] ) ? \mb_strtolower( \trim( (string) $invoice['status'] ) ) : '';
        $orderId = isset( $invoice['order_id'] ) ? (int) $invoice['order_id'] : 0;

        if ( $orderId <= 0 )
        {
            \IPS\Output::i()->sendOutput( 'MISSING_ORDER_ID', 400 );
            return;
        }

        try
        {
            $transaction = \IPS\nexus\Transaction::load( $orderId );
        }
        catch ( \OutOfRangeException $e )
        {
            /* Unknown transaction: acknowledge so Paygate stops retrying */
            \IPS\Output::i()->sendOutput( 'TRANSACTION_NOT_FOUND', 200 );
            return;
        }

        /* Only act on transactions that actually belong to a Paygate method */
        if ( !( $transaction->method instanceof \IPS\paygate\Paygate ) )
        {
            \IPS\Output::i()->sendOutput( 'WRONG_GATEWAY', 200 );
            return;
        }

        /* Keep the Paygate invoice id for admin reference */
        if ( isset( $invoice['id'] ) && \is_scalar( $invoice['id'] ) && empty( $transaction->gw_id ) )
        {
            $transaction->gw_id = (string) $invoice['id'];
            $transaction->save();
        }

        try
        {
            switch ( $status )
            {
                case 'paid':
                case 'overpaid':
                case 'settled':
                    $this->applyPaidTransition( $transaction );
                    break;

                case 'underpaid':
                    $this->applyHoldTransition( $transaction );
                    break;

                case 'expired':
                case 'cancelled':
                case 'canceled':
                    $this->applyRefusedTransition( $transaction, $status );
                    break;

                default:
                    /* pending / detected / unknown statuses: nothing to do */
                    break;
            }
        }
        catch ( \Throwable $e )
        {
            \IPS\Log::log( $e, 'paygate_webhook' );
            \IPS\Output::i()->sendOutput( 'UNABLE_TO_PROCESS', 500 );
            return;
        }

        \IPS\Output::i()->sendOutput( 'OK', 200 );
    }

    /**
     * Verify HMAC signature against api_secret of every configured Paygate method.
     * (Same secret-collection pattern as reference gateways: iterate
     * \IPS\nexus\Gateway::roots() without trusting untrusted payload data.)
     *
     * @param   string  $body       Raw request body
     * @param   string  $signature  Hex HMAC from X-Signature header
     * @return  bool
     */
    protected function verifySignature( $body, $signature )
    {
        foreach ( \IPS\nexus\Gateway::roots() as $gateway )
        {
            if ( !( $gateway instanceof \IPS\paygate\Paygate ) )
            {
                continue;
            }

            $settings = \json_decode( $gateway->settings, TRUE );
            if ( !\is_array( $settings ) || empty( $settings['api_secret'] ) )
            {
                continue;
            }

            $expected = \hash_hmac( 'sha256', $body, (string) $settings['api_secret'] );
            if ( \hash_equals( $expected, $signature ) )
            {
                return TRUE;
            }
        }

        return FALSE;
    }

    /**
     * Terminal statuses that must never be overwritten (idempotency).
     *
     * @param   string  $status
     * @return  bool
     */
    protected function isTerminalStatus( $status )
    {
        return \in_array( (string) $status, array(
            \IPS\nexus\Transaction::STATUS_PAID,
            \IPS\nexus\Transaction::STATUS_REFUSED,
            \IPS\nexus\Transaction::STATUS_PART_REFUNDED,
            \IPS\nexus\Transaction::STATUS_REFUNDED,
        ), TRUE );
    }

    /**
     * paid / overpaid / settled -> approve via the standard IPS
     * fraud-check-and-capture pipeline (marks transaction paid and
     * fulfils the invoice). Already-approved transactions are skipped.
     *
     * @param   \IPS\nexus\Transaction  $transaction
     * @return  void
     */
    protected function applyPaidTransition( \IPS\nexus\Transaction $transaction )
    {
        if ( $this->isTerminalStatus( $transaction->status ) )
        {
            return;
        }

        /* Guard against concurrent double-capture: re-fetch the current
           status from the database immediately before the state change */
        try
        {
            $fresh = \IPS\nexus\Transaction::load( $transaction->id );
            if ( $this->isTerminalStatus( $fresh->status ) )
            {
                return;
            }
            $transaction = $fresh;
        }
        catch ( \OutOfRangeException $e )
        {
            return;
        }

        $maxMind = NULL;
        if ( \IPS\Settings::i()->maxmind_key )
        {
            $maxMind = new \IPS\nexus\Fraud\MaxMind\Request;
            $maxMind->setTransaction( $transaction );
        }

        $transaction->checkFraudRulesAndCapture( $maxMind );
    }

    /**
     * underpaid -> hold for manual review in AdminCP.
     *
     * @param   \IPS\nexus\Transaction  $transaction
     * @return  void
     */
    protected function applyHoldTransition( \IPS\nexus\Transaction $transaction )
    {
        if ( $this->isTerminalStatus( $transaction->status ) || $transaction->status === \IPS\nexus\Transaction::STATUS_HELD )
        {
            return;
        }

        $transaction->status = \IPS\nexus\Transaction::STATUS_HELD;
        $extra = $transaction->extra;
        $extra['history'][] = array(
            's'       => \IPS\nexus\Transaction::STATUS_HELD,
            'on'      => \time(),
            'noteRaw' => 'paygate_underpaid',
        );
        $transaction->extra = $extra;
        $transaction->save();

        /* Notify admins about the held transaction if the method exists on this IPS version */
        if ( \method_exists( $transaction, 'sendNotification' ) )
        {
            $transaction->sendNotification();
        }
    }

    /**
     * expired / cancelled -> refuse the transaction.
     *
     * @param   \IPS\nexus\Transaction  $transaction
     * @param   string                  $reason
     * @return  void
     */
    protected function applyRefusedTransition( \IPS\nexus\Transaction $transaction, $reason )
    {
        if ( $this->isTerminalStatus( $transaction->status ) )
        {
            return;
        }

        $transaction->status = \IPS\nexus\Transaction::STATUS_REFUSED;
        $extra = $transaction->extra;
        $extra['history'][] = array(
            's'       => \IPS\nexus\Transaction::STATUS_REFUSED,
            'on'      => \time(),
            'noteRaw' => 'paygate_' . (string) $reason,
        );
        $transaction->extra = $extra;
        $transaction->save();
    }
}
