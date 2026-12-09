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

namespace WebtechSolutions\AiCore\Model\Gateway;

use Laminas\Http\Request;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\LaminasClientFactory;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use WebtechSolutions\AiCore\Api\GatewayClientInterface;
use WebtechSolutions\AiCore\Helper\Config;
use WebtechSolutions\AiCore\Model\AiLogRepository;
use WebtechSolutions\AiCore\Model\Gateway\Exception\GatewayException;
use WebtechSolutions\AiCore\Model\Gateway\Exception\NonRetryableException;
use WebtechSolutions\AiCore\Model\Gateway\Exception\RetryableException;
use WebtechSolutions\AiCore\Model\Sanitizer;

class Client implements GatewayClientInterface
{
    public const VERSION = '2.0.0';

    /** Error codes the gateway reports that a retry cannot fix. */
    private const NON_RETRYABLE_CODES = [
        'invalid_api_key', 'subscription_inactive', 'missing_store_domain', 'domain_not_allowed',
        'task_not_allowed', 'unknown_task', 'quota_exceeded', 'validation_failed', 'payload_too_large',
    ];

    /** Error codes the gateway reports that are temporary. */
    private const RETRYABLE_CODES = ['rate_limited', 'upstream_unavailable', 'internal_error'];

    /** Codes worth an admin notification (at most once an hour each). */
    private const NOTIFY_CODES = [
        'quota_exceeded' => 'The monthly AI credit quota is exhausted. Upgrade the plan or wait for the next period.',
        'subscription_inactive' => 'The AI gateway subscription is not active. Check the subscription and payment.',
        'invalid_api_key' => 'The AI gateway rejected the API key. Check it in the AI Central Settings.',
        'domain_not_allowed' => 'This store domain is not registered for the AI gateway subscription.',
    ];

    private const NOTIFY_INTERVAL = 3600;

    public function __construct(
        private readonly LaminasClientFactory $clientFactory,
        private readonly Json $json,
        private readonly Config $config,
        private readonly Sanitizer $sanitizer,
        private readonly StoreManagerInterface $storeManager,
        private readonly AiLogRepository $aiLogRepository,
        private readonly NotifierInterface $notifier,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger
    ) {
    }

    public function run(string $task, array $data): array
    {
        $response = $this->request(Request::METHOD_POST, '/v1/' . ltrim($task, '/'), $this->sanitizer->mask($data), $task);

        return is_array($response['data'] ?? null) ? $response['data'] : [];
    }

    public function status(): array
    {
        return $this->request(Request::METHOD_GET, '/v1/status', null, 'status', false);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     * @throws GatewayException
     */
    private function request(string $method, string $path, ?array $payload, string $task, bool $notify = true): array
    {
        $started = microtime(true);
        $status = 0;
        $requestId = null;

        try {
            if (!$this->config->isEnabled()) {
                throw new NonRetryableException('The AI gateway integration is disabled.', 'disabled');
            }

            $timeout = $this->config->getTimeout();
            $client = $this->clientFactory->create();
            $client->setUri($this->config->getGatewayUrl() . $path);
            $client->setMethod($method);
            $client->setHeaders([
                'Authorization' => 'Bearer ' . $this->config->getApiKey(),
                'X-Store-Domain' => $this->getStoreHost(),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => 'WebtechSolutions-AiCore/' . self::VERSION,
            ]);
            $client->setOptions(['timeout' => $timeout, 'maxredirects' => 0]);

            if ($payload !== null) {
                $client->setRawBody($this->json->serialize($payload));
            }

            try {
                $response = $client->send();
            } catch (\Throwable $e) {
                throw new RetryableException(
                    'AI gateway request failed: ' . $e->getMessage(),
                    'network_error',
                    null,
                    0,
                    $e
                );
            }

            $status = (int)$response->getStatusCode();
            $requestId = $response->getHeaders()->get('X-Request-Id')
                ? (string)$response->getHeaders()->get('X-Request-Id')->getFieldValue()
                : null;
            $decoded = $this->decode((string)$response->getBody());

            if ($status >= 200 && $status < 300) {
                if ($decoded === null) {
                    throw new RetryableException('The AI gateway returned an invalid response.', 'invalid_response', $requestId, $status);
                }

                $this->logCall($task, $status, 'success', null, $requestId, $started);

                return $decoded;
            }

            throw $this->exceptionFor($status, $decoded, $requestId);
        } catch (GatewayException $e) {
            $this->logger->warning('AiCore gateway call failed', [
                'task' => $task,
                'code' => $e->getErrorCode(),
                'status' => $status,
                'request_id' => $e->getRequestId() ?? $requestId,
            ]);
            $this->logCall($task, $status, $this->logStatus($e), $e->getErrorCode() . ': ' . $e->getMessage(), $e->getRequestId() ?? $requestId, $started);

            if ($notify) {
                $this->notifyAdmin($e->getErrorCode());
            }

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $body): ?array
    {
        if ($body === '') {
            return null;
        }

        try {
            $decoded = $this->json->unserialize($body);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed>|null $decoded
     */
    private function exceptionFor(int $status, ?array $decoded, ?string $requestId): GatewayException
    {
        $error = $decoded['error'] ?? [];
        $code = is_string($error['code'] ?? null) ? $error['code'] : null;
        $message = is_string($error['message'] ?? null) ? $error['message'] : 'AI gateway answered HTTP ' . $status . '.';
        $requestId = (is_string($error['request_id'] ?? null) ? $error['request_id'] : null) ?? $requestId;

        if ($code !== null && in_array($code, self::NON_RETRYABLE_CODES, true)) {
            return new NonRetryableException($message, $code, $requestId, $status);
        }

        if ($code !== null && in_array($code, self::RETRYABLE_CODES, true)) {
            return new RetryableException($message, $code, $requestId, $status);
        }

        // Unknown code: decide by HTTP status class
        $code ??= 'http_' . $status;

        return $status >= 500
            ? new RetryableException($message, $code, $requestId, $status)
            : new NonRetryableException($message, $code, $requestId, $status);
    }

    private function getStoreHost(): string
    {
        $host = parse_url((string)$this->storeManager->getStore()->getBaseUrl(), PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    private function logStatus(GatewayException $e): string
    {
        return match ($e->getErrorCode()) {
            'rate_limited' => 'rate_limited',
            'invalid_api_key' => 'auth_error',
            default => 'error',
        };
    }

    private function logCall(string $task, int $httpStatus, string $status, ?string $error, ?string $requestId, float $started): void
    {
        $meta = sprintf('request_id=%s; %d ms', $requestId ?? '-', (int)((microtime(true) - $started) * 1000));

        try {
            // Metadata only: no prompt (it lives on the server) and no payload content.
            $this->aiLogRepository->log(
                model: 'gateway',
                prompt: '',
                requestData: [],
                responseData: null,
                httpStatus: $httpStatus,
                status: $status,
                errorMessage: mb_substr($error !== null ? $error . ' | ' . $meta : $meta, 0, 1024),
                module: $task
            );
        } catch (\Throwable $e) {
            $this->logger->error('AiCore: failed to write the AI log: ' . $e->getMessage());
        }
    }

    private function notifyAdmin(string $code): void
    {
        if (!isset(self::NOTIFY_CODES[$code])) {
            return;
        }

        $flag = 'aicore_gateway_notice_' . $code;
        if ($this->cache->load($flag)) {
            return;
        }

        $this->cache->save('1', $flag, [], self::NOTIFY_INTERVAL);
        $this->notifier->addMajor((string)__('AI gateway: %1', $code), (string)__(self::NOTIFY_CODES[$code]));
    }
}
