<?php
// vim: set ts=4 sw=4 sts=4 et:

/**
 * Paygate crypto payments module for X-Cart 5
 *
 * @category  X-Cart 5
 * @author    Paygate <support@paygate.love>
 * @copyright Copyright (c) 2026 Paygate
 * @license   https://opensource.org/licenses/MIT MIT
 * @link      https://paygate.love/
 */

namespace XLite\Module\Paygate\Crypto;

/**
 * Paygate crypto payments module
 */
abstract class Main extends \XLite\Module\AModule
{
    /**
     * Author name
     *
     * @return string
     */
    public static function getAuthorName()
    {
        return 'Paygate';
    }

    /**
     * Module name
     *
     * @return string
     */
    public static function getModuleName()
    {
        return 'Paygate crypto payments';
    }

    /**
     * Get module major version
     *
     * @return string
     */
    public static function getMajorVersion()
    {
        return '5.3';
    }

    /**
     * Module version
     *
     * @return string
     */
    public static function getMinorVersion()
    {
        return '0';
    }

    /**
     * Module description
     *
     * @return string
     */
    public static function getDescription()
    {
        return 'Accept cryptocurrency payments (BTC, ETH, USDT and more) via Paygate. '
            . 'The customer is redirected to a hosted Paygate checkout page and the order '
            . 'is completed automatically after the payment is confirmed on-chain.';
    }
}
