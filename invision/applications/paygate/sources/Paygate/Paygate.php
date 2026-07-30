<?php
/**
 * @brief       Paygate Crypto Gateway for Invision Community Commerce (Nexus)
 * @package     Invision Community
 * @subpackage  Paygate
 *
 * Structure follows real third-party IPS4 Commerce gateways
 * (redirect gateway: auth() creates a hosted checkout and redirects;
 * webhook front-controller confirms payment).
 */

namespace IPS\paygate;

/* To prevent PHP errors (extending class does not exist) revealing path */
if ( !\defined( '\IPS\SUITE_UNIQUE_KEY' ) )
{
    header( ( isset( $_SERVER['SERVER_PROTOCOL'] ) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.0' ) . ' 403 Forbidden' );
    exit;
}

/**
 * Paygate Gateway
 */
class _Paygate extends \IPS\nexus\Gateway
{
    /* Crypto payments: no gateway-side refunds */
    const SUPPORTS_REFUNDS = FALSE;
    const SUPPORTS_PARTIAL_REFUNDS = FALSE;

    const DEFAULT_BASE_URL = 'https://paygate.love';

    /**
     * Authorize: create a Paygate hosted checkout and redirect the customer.
     *
     * @param   \IPS\nexus\Transaction                  $transaction    Transaction
     * @param   array|\IPS\nexus\Customer\CreditCard    $values         Values from form
     * @param   \IPS\nexus\Fraud\MaxMind\Request|NULL   $maxMind        Optional MaxMind request
     * @return  \IPS\DateTime|NULL
     * @throws  \LogicException
     */
    public function auth( \IPS\nexus\Transaction $transaction, $values, \IPS\nexus\Fraud\MaxMind\Request $maxMind = NULL, $recurrings = array(), $source = NULL )
    {
        $settings = $this->paygateSettings();

        /* Persist transaction first so $transaction->id exists for order_id / return URL */
        $transaction->status = \IPS\nexus\Transaction::STATUS_GATEWAY_PENDING;
        $transaction->save();

        $payload = array(
            'amount'         => $this->formatAmount( $transaction->amount ),
            'quote_currency' => \mb_strtoupper( (string) $transaction->amount->currency ),
            'order_id'       => (string) (int) $transaction->id,
            'callback_url'   => (string) \IPS\Http\Url::internal( 'app=paygate&module=webhook&controller=webhook', 'front' ),
            'success_url'    => (string) $transaction->url()->setQueryString( 'pending', 1 ),
        );

        try
        {
            $response = $this->apiRequest( $settings, '/v1/checkouts', $payload );
        }
        catch ( \Exception $e )
        {
            \IPS\Log::log( $e, 'paygate_auth' );
            throw new \LogicException( 'gateway_err' );
        }

        if ( !\is_array( $response ) || empty( $response['checkout_url'] ) || !\is_string( $response['checkout_url'] ) )
        {
            \IPS\Log::log( 'Paygate checkout create failed: ' . \json_encode( $response ), 'paygate_auth' );
            throw new \LogicException( 'gateway_err' );
        }

        /* Store the Paygate invoice id (if returned) for admin reference */
        if ( isset( $response['id'] ) && \is_scalar( $response['id'] ) )
        {
            $transaction->gw_id = (string) $response['id'];
            $transaction->save();
        }

        \IPS\Output::i()->redirect( \IPS\Http\Url::external( $response['checkout_url'] ) );
        return NULL;
    }

    /**
     * Basic validity check: gateway is usable when credentials are configured.
     *
     * @param   \IPS\nexus\Money            $amount
     * @param   \IPS\GeoLocation|NULL       $billingAddress
     * @param   \IPS\nexus\Customer|NULL    $customer
     * @param   array                       $recurrings
     * @return  bool|string
     */
    public function checkValidity( \IPS\nexus\Money $amount, \IPS\GeoLocation $billingAddress = NULL, \IPS\nexus\Customer $customer = NULL, $recurrings = array() )
    {
        $settings = \json_decode( $this->settings, TRUE );
        if ( !\is_array( $settings ) || empty( $settings['api_key'] ) || empty( $settings['api_secret'] ) )
        {
            return FALSE;
        }

        return TRUE;
    }

    /**
     * Void — nothing to do gateway-side for an unpaid crypto invoice.
     * The customer simply lets the Paygate invoice expire.
     *
     * @param   \IPS\nexus\Transaction  $transaction
     * @return  void
     */
    public function void( \IPS\nexus\Transaction $transaction )
    {
        /* No remote void endpoint; local status change is handled by Commerce. */
    }

    /**
     * Capture — payment is captured by the customer paying on-chain;
     * webhook flips the transaction to paid. Nothing to do here.
     *
     * @param   \IPS\nexus\Transaction  $transaction
     * @return  void
     */
    public function capture( \IPS\nexus\Transaction $transaction )
    {
        /* Funds are captured when the Paygate webhook reports paid/settled. */
    }

    /**
     * Refunds are not supported (crypto).
     *
     * @param   \IPS\nexus\Transaction  $transaction
     * @param   \IPS\nexus\Money|NULL   $amount
     * @param   string|NULL             $reason
     * @return  mixed
     * @throws  \RuntimeException
     */
    public function refund( \IPS\nexus\Transaction $transaction, $amount = NULL, $reason = NULL )
    {
        throw new \RuntimeException( 'paygate_refunds_not_supported' );
    }

    /**
     * Gateway settings form (AdminCP -> Commerce -> Payment Methods).
     *
     * @param   \IPS\Helpers\Form   $form
     * @return  void
     */
    public function settings( &$form )
    {
        $current = \json_decode( $this->settings, TRUE );
        if ( !\is_array( $current ) )
        {
            $current = array();
        }

        $form->add( new \IPS\Helpers\Form\Text( 'paygate_api_key', isset( $current['api_key'] ) ? $current['api_key'] : '', TRUE ) );
        $form->add( new \IPS\Helpers\Form\Text( 'paygate_api_secret', isset( $current['api_secret'] ) ? $current['api_secret'] : '', TRUE ) );
        $form->add( new \IPS\Helpers\Form\Text( 'paygate_base_url', isset( $current['base_url'] ) ? $current['base_url'] : static::DEFAULT_BASE_URL, TRUE ) );

        $webhookUrl = (string) \IPS\Http\Url::internal( 'app=paygate&module=webhook&controller=webhook', 'front' );
        $safeUrl = \htmlspecialchars( $webhookUrl, ENT_QUOTES | ENT_DISALLOWED, 'UTF-8' );
        $form->addHtml( '<div class="ipsMessage ipsMessage_info"><strong>' . \IPS\Member::loggedIn()->language()->addToStack( 'paygate_webhook_url' ) . ':</strong> ' . $safeUrl . '</div>' );
    }

    /**
     * Validate and normalize settings on save.
     *
     * @param   array   $settings
     * @return  array
     * @throws  \DomainException
     */
    public function testSettings( $settings )
    {
        if ( !\is_array( $settings ) )
        {
            throw new \DomainException( 'paygate_invalid_settings' );
        }

        $settings['api_key']    = isset( $settings['api_key'] ) ? \trim( (string) $settings['api_key'] ) : '';
        $settings['api_secret'] = isset( $settings['api_secret'] ) ? \trim( (string) $settings['api_secret'] ) : '';
        $settings['base_url']   = isset( $settings['base_url'] ) ? \rtrim( \trim( (string) $settings['base_url'] ), '/' ) : '';

        if ( $settings['base_url'] === '' )
        {
            $settings['base_url'] = static::DEFAULT_BASE_URL;
        }

        if ( !\preg_match( '#^https://#i', $settings['base_url'] ) )
        {
            throw new \DomainException( 'paygate_base_url_https_required' );
        }

        if ( $settings['api_key'] === '' || $settings['api_secret'] === '' )
        {
            throw new \DomainException( 'paygate_missing_required_settings' );
        }

        return $settings;
    }

    /**
     * Decode this gateway instance's settings, with defaults.
     *
     * @return  array
     * @throws  \LogicException
     */
    public function paygateSettings()
    {
        $settings = \json_decode( $this->settings, TRUE );
        if ( !\is_array( $settings ) || empty( $settings['api_key'] ) )
        {
            throw new \LogicException( 'paygate_missing_required_settings' );
        }

        $settings['base_url'] = ( isset( $settings['base_url'] ) && $settings['base_url'] !== '' )
            ? \rtrim( (string) $settings['base_url'], '/' )
            : static::DEFAULT_BASE_URL;

        return $settings;
    }

    /**
     * Format transaction amount as decimal string ("12.34") using the
     * currency's number of decimals (same helper source as minor-unit
     * conversion in reference gateways).
     *
     * @param   \IPS\nexus\Money    $money
     * @return  string
     */
    protected function formatAmount( \IPS\nexus\Money $money )
    {
        $decimals = \IPS\nexus\Money::numberOfDecimalsForCurrency( $money->currency );
        return \number_format( (float) (string) $money->amount, $decimals, '.', '' );
    }

    /**
     * POST JSON to the Paygate API with X-Api-Key auth. TLS peer verification enforced.
     *
     * @param   array   $settings   Gateway settings
     * @param   string  $path       API path, e.g. /v1/checkouts
     * @param   array   $payload    JSON payload
     * @return  array|NULL
     * @throws  \RuntimeException
     */
    protected function apiRequest( array $settings, $path, array $payload )
    {
        $body = \json_encode( $payload );
        if ( !\is_string( $body ) )
        {
            throw new \RuntimeException( 'Unable to encode Paygate payload' );
        }

        $ch = \curl_init( $settings['base_url'] . $path );
        \curl_setopt_array( $ch, array(
            CURLOPT_POST            => TRUE,
            CURLOPT_POSTFIELDS      => $body,
            CURLOPT_RETURNTRANSFER  => TRUE,
            CURLOPT_TIMEOUT         => 20,
            CURLOPT_CONNECTTIMEOUT  => 10,
            CURLOPT_SSL_VERIFYPEER  => TRUE,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_HTTPHEADER      => array(
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Api-Key: ' . $settings['api_key'],
            ),
        ) );

        $raw = \curl_exec( $ch );
        $errno = \curl_errno( $ch );
        $error = \curl_error( $ch );
        $httpCode = (int) \curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
        \curl_close( $ch );

        if ( $raw === FALSE || $errno !== 0 )
        {
            throw new \RuntimeException( 'Paygate API request failed: ' . $error );
        }

        if ( $httpCode < 200 || $httpCode >= 300 )
        {
            throw new \RuntimeException( 'Paygate API HTTP ' . $httpCode . ': ' . \mb_substr( (string) $raw, 0, 500 ) );
        }

        $decoded = \json_decode( (string) $raw, TRUE );
        return \is_array( $decoded ) ? $decoded : NULL;
    }
}
