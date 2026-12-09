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

class GatewayException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $errorCode = 'internal_error',
        private readonly ?string $requestId = null,
        private readonly bool $retryable = false,
        int $httpStatus = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }
}
