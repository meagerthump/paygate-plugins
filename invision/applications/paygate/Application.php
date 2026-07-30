<?php
/**
 * @brief   Paygate Crypto Gateway Application Class
 * @package Invision Community
 * @subpackage  Paygate
 */

namespace IPS\paygate;

/* To prevent PHP errors (extending class does not exist) revealing path */
if ( !\defined( '\IPS\SUITE_UNIQUE_KEY' ) )
{
    header( ( isset( $_SERVER['SERVER_PROTOCOL'] ) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.0' ) . ' 403 Forbidden' );
    exit;
}

/**
 * Paygate Application Class
 */
class _Application extends \IPS\Application
{
}
