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

use InvalidArgumentException;
use YounitedPaySDK\Model\Error;
use YounitedPaySDK\Model\ArrayCollection;

/**
 * Default Response
 */
class DefaultResponse extends AbstractResponse
{
    /**
     * Get isntance of a response
     * @param string $classname
     *
     * @return DefaultResponse
     */
    public static function getInstance($classname)
    {
        return new $classname();
    }

    /**
     * @inherit
     */
    public function getModel()
    {
        // Status first: an error with an empty body must not look like an empty success.
        // The raw body may contain customer data: it stays available through getBody() only,
        // so that an integration logs it deliberately
        $error = $this->getErrorModel(false);
        if ($error !== false) {
            return $error->setErrors([$this->getReasonPhrase()]);
        }

        $content = (string) $this->stream;
        if (empty($content) === true) {
            return new ArrayCollection();
        }

        $output = json_decode($content, true);
        if (JSON_ERROR_NONE !== json_last_error()) {
            throw new InvalidArgumentException(
                'Response body is not valid JSON: ' . json_last_error_msg()
            );
        }
        if (empty($output) === true) {
            return new ArrayCollection();
        }

        return new ArrayCollection($output);
    }
}
