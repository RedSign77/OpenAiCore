<?php

/**
 * AiCore
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Proprietary License that is bundled
 * with this package in the file COPYING.txt.
 *
 * @category   Vendor
 * @package    WebtechSolutions_AiCore
 * @copyright  Copyright (c) 2026 Webtech Solutions
 * @license    Proprietary
 */

declare(strict_types=1);

namespace WebtechSolutions\AiCore\Model\Gateway\Exception;

use WebtechSolutions\AiAsyncProcessor\Api\NonRetryableExceptionInterface;

/**
 * The gateway rejected the request for a reason a retry cannot fix.
 */
class NonRetryableException extends GatewayException implements NonRetryableExceptionInterface
{
    public function __construct(
        string $message,
        string $errorCode = 'validation_failed',
        ?string $requestId = null,
        int $httpStatus = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $errorCode, $requestId, false, $httpStatus, $previous);
    }
}
