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

namespace YounitedPaySDK\Request\NewAPI;

use InvalidArgumentException;
use YounitedPaySDK\Model\AbstractModel;
use YounitedPaySDK\Model\NewAPI\Request\CancelPayment;
use YounitedPaySDK\Request\AbstractRequest;
use YounitedPaySDK\Response\NewAPI\CancelPaymentResponse;

/**
 * Cancel Payment Request Class
 */
class CancelPaymentRequest extends AbstractRequest
{
    /**
     * @var string
     */
    protected $apiVersion = '2025-01-01';

    /**
     * @var string
     */
    protected $requestTarget = '/payments/{id}/cancel';

    /**
     * @var string
     */
    protected $method = 'POST';

    /** @var string */
    protected $response = CancelPaymentResponse::class;

    /**
     * @inherit
     */
    public function setModel(AbstractModel $body)
    {
        if ($body instanceof CancelPayment) {
            return parent::setModel($body);
        }

        throw new InvalidArgumentException(
            'Body must be an instance of ' .  CancelPayment::class . ' but ' . get_class($body) . ' is given.'
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function resolveRequestTarget(AbstractModel $body)
    {
        /** @var CancelPayment $body */
        return $this->fillRequestTarget('{id}', $body->getId());
    }
}
