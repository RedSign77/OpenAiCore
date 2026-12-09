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

/**
 * Temporary failure (rate limit, upstream outage, network error); trying again later may succeed.
 */
class RetryableException extends GatewayException
{
    public function __construct(
        string $message,
        string $errorCode = 'upstream_unavailable',
        ?string $requestId = null,
        int $httpStatus = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $errorCode, $requestId, true, $httpStatus, $previous);
    }
}
