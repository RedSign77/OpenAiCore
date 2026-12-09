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

namespace WebtechSolutions\AiCore\Api;

use WebtechSolutions\AiCore\Model\Gateway\Exception\GatewayException;

/**
 * Client of the Webtech Solutions AI gateway. Prompts and models live on the
 * server; the caller only names the task and supplies its input.
 */
interface GatewayClientInterface
{
    /**
     * @param string               $task Canonical server-side task name, e.g. 'insight/clv'
     * @param array<string, mixed> $data Task input (PII is masked by the client before sending)
     * @return array<string, mixed> The 'data' part of the response
     * @throws GatewayException
     */
    public function run(string $task, array $data): array;

    /**
     * Raw GET /v1/status response (used by the "Test connection" button).
     *
     * @return array<string, mixed>
     * @throws GatewayException
     */
    public function status(): array;
}
