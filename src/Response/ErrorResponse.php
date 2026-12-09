<?php

/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * PHP version 5.6+
 *
 * @category  YounitedpaySDK
 * @package   Ecommerceyounitedpaysdk
 * @author    202-ecommerce <tech@202-ecommerce.com>
 * @copyright 2022 (c) 202-ecommerce
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 * @link      https://api.sandbox-younited-pay.com/
 */

namespace YounitedPaySDK\Response;

use YounitedPaySDK\Model\Error;

/**
 * API client
 */
class ErrorResponse extends AbstractResponse
{
    /**
     * @inherit
     */
    public function getModel()
    {
        // Title = reason phrase (e.g. the token failure cause), status = status code
        $model = $this->getErrorModel(false);

        return $model !== false ? $model : new Error();
    }
}
