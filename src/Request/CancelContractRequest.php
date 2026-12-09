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

namespace YounitedPaySDK\Request;

use InvalidArgumentException;
use YounitedPaySDK\Model\AbstractModel;
use YounitedPaySDK\Model\CancelContract;
use YounitedPaySDK\Response\CancelContractResponse;

/**
 * Cancel Contract Request Class
 */
class CancelContractRequest extends AbstractRequest
{
    /**
     * @var string
     */
    protected $requestTarget = '/Contract/{contractReference}';

    /**
     * @var string
     */
    protected $method = 'DELETE';

    /** @var string */
    protected $response = CancelContractResponse::class;

    /**
     * @inherit
     */
    public function setModel(AbstractModel $body)
    {
        if ($body instanceof CancelContract) {
            return parent::setModel($body);
        }

        throw new InvalidArgumentException(
            'Body must be an instance of ' .  CancelContract::class . ' but ' . get_class($body) . ' is given.'
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function resolveRequestTarget(AbstractModel $body)
    {
        /** @var CancelContract $body */
        return $this->fillRequestTarget('{contractReference}', $body->getContractReference());
    }
}
