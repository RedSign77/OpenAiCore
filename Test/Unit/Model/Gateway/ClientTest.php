<?php

declare(strict_types=1);

namespace WebtechSolutions\AiCore\Test\Unit\Model\Gateway;

use Laminas\Http\Response;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\LaminasClient;
use Magento\Framework\HTTP\LaminasClientFactory;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use WebtechSolutions\AiCore\Helper\Config;
use WebtechSolutions\AiCore\Model\AiLogRepository;
use WebtechSolutions\AiCore\Model\Gateway\Client;
use WebtechSolutions\AiCore\Model\Gateway\Exception\GatewayException;
use WebtechSolutions\AiCore\Model\Gateway\Exception\NonRetryableException;
use WebtechSolutions\AiCore\Model\Gateway\Exception\RetryableException;
use WebtechSolutions\AiCore\Model\Sanitizer;

class ClientTest extends TestCase
{
    private LaminasClient&MockObject $http;
    private AiLogRepository&MockObject $aiLog;
    private NotifierInterface&MockObject $notifier;
    private CacheInterface&MockObject $cache;
    private Client $client;

    protected function setUp(): void
    {
        $this->http = $this->createMock(LaminasClient::class);
        $factory = $this->createMock(LaminasClientFactory::class);
        $factory->method('create')->willReturn($this->http);

        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getGatewayUrl')->willReturn('https://api.ws.test');
        $config->method('getApiKey')->willReturn('wts_live_secret');
        $config->method('getTimeout')->willReturn(25);

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.example.com:8443/en/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->aiLog = $this->createMock(AiLogRepository::class);
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->cache = $this->createMock(CacheInterface::class);

        $this->client = new Client(
            $factory,
            new Json(),
            $config,
            new Sanitizer(),
            $storeManager,
            $this->aiLog,
            $this->notifier,
            $this->cache,
            $this->createMock(LoggerInterface::class)
        );
    }

    private function response(int $status, array|string $body, array $headers = []): Response
    {
        $response = new Response();
        $response->setStatusCode($status);
        $response->setContent(is_array($body) ? json_encode($body) : $body);
        foreach ($headers as $name => $value) {
            $response->getHeaders()->addHeaderLine($name, $value);
        }

        return $response;
    }

    public function testRunSendsCorrectRequestAndReturnsOnlyData(): void
    {
        $this->http->expects($this->once())->method('setUri')->with('https://api.ws.test/v1/insight/clv');
        $this->http->expects($this->once())->method('setMethod')->with('POST');
        $this->http->expects($this->once())->method('setHeaders')->with($this->callback(function (array $h): bool {
            return $h['Authorization'] === 'Bearer wts_live_secret'
                && $h['X-Store-Domain'] === 'shop.example.com'
                && $h['Content-Type'] === 'application/json'
                && $h['Accept'] === 'application/json'
                && str_starts_with($h['User-Agent'], 'WebtechSolutions-AiCore/');
        }));
        $this->http->expects($this->once())->method('setOptions')->with($this->callback(fn (array $o) => $o['timeout'] === 25));
        $this->http->expects($this->once())->method('setRawBody')->with($this->callback(function (string $body): bool {
            $decoded = json_decode($body, true);

            // PII is masked before sending
            return $decoded['note'] === '[EMAIL_MASKED]' && $decoded['order_count'] === 3;
        }));
        $this->http->method('send')->willReturn($this->response(200, [
            'data' => ['segment' => 'VIP', 'score' => 0.9],
            'meta' => ['task' => 'insight/clv'],
        ], ['X-Request-Id' => 'req-1']));
        $this->aiLog->expects($this->once())->method('log')->with(
            'gateway',
            '',
            [],
            null,
            200,
            'success',
            0,
            0,
            0,
            $this->stringContains('request_id=req-1'),
            'insight/clv'
        );

        $this->assertSame(
            ['segment' => 'VIP', 'score' => 0.9],
            $this->client->run('insight/clv', ['order_count' => 3, 'note' => 'john@example.com'])
        );
    }

    public function testStatusUsesGetAndReturnsRawResponse(): void
    {
        $this->http->expects($this->once())->method('setUri')->with('https://api.ws.test/v1/status');
        $this->http->expects($this->once())->method('setMethod')->with('GET');
        $this->http->expects($this->never())->method('setRawBody');
        $this->http->method('send')->willReturn($this->response(200, ['quota' => ['remaining' => 5], 'tasks' => ['insight/clv']]));

        $this->assertSame(
            ['quota' => ['remaining' => 5], 'tasks' => ['insight/clv']],
            $this->client->status()
        );
    }

    #[DataProvider('nonRetryableProvider')]
    public function testNonRetryableCodesMapToNonRetryableException(string $code, int $status): void
    {
        $this->http->method('send')->willReturn($this->response($status, ['error' => [
            'code' => $code, 'message' => 'msg', 'request_id' => 'req-9', 'retryable' => false,
        ]]));

        try {
            $this->client->run('insight/clv', []);
            $this->fail('Exception expected');
        } catch (NonRetryableException $e) {
            $this->assertSame($code, $e->getErrorCode());
            $this->assertFalse($e->isRetryable());
            $this->assertSame('req-9', $e->getRequestId());
        }
    }

    public static function nonRetryableProvider(): array
    {
        return [
            ['invalid_api_key', 401], ['subscription_inactive', 403], ['missing_store_domain', 400],
            ['domain_not_allowed', 403], ['task_not_allowed', 403], ['unknown_task', 404],
            ['quota_exceeded', 402], ['validation_failed', 422], ['payload_too_large', 413],
        ];
    }

    #[DataProvider('retryableProvider')]
    public function testRetryableCodesMapToRetryableException(string $code, int $status): void
    {
        $this->http->method('send')->willReturn($this->response($status, ['error' => ['code' => $code, 'message' => 'msg']]));

        try {
            $this->client->run('insight/clv', []);
            $this->fail('Exception expected');
        } catch (RetryableException $e) {
            $this->assertSame($code, $e->getErrorCode());
            $this->assertTrue($e->isRetryable());
        }
    }

    public static function retryableProvider(): array
    {
        return [['rate_limited', 429], ['upstream_unavailable', 503], ['internal_error', 500]];
    }

    public function testUnknownCodeIsDecidedByStatusClass(): void
    {
        $this->http->method('send')->willReturn($this->response(502, 'Bad gateway'));
        try {
            $this->client->run('insight/clv', []);
            $this->fail('Exception expected');
        } catch (GatewayException $e) {
            $this->assertInstanceOf(RetryableException::class, $e);
        }

        $http = $this->createMock(LaminasClient::class);
        $http->method('send')->willReturn($this->response(418, ['error' => ['code' => 'teapot', 'message' => 'x']]));
        $factory = $this->createMock(LaminasClientFactory::class);
        $factory->method('create')->willReturn($http);
        $client = $this->clientWith($factory);

        $this->expectException(NonRetryableException::class);
        $client->run('insight/clv', []);
    }

    public function testNetworkErrorIsRetryable(): void
    {
        $this->http->method('send')->willThrowException(new \RuntimeException('timeout'));

        $this->expectException(RetryableException::class);
        $this->client->run('insight/clv', []);
    }

    public function testAdminIsNotifiedAtMostOncePerHourPerCode(): void
    {
        $this->http->method('send')->willReturn($this->response(402, ['error' => ['code' => 'quota_exceeded', 'message' => 'x']]));
        $this->cache->method('load')->willReturnOnConsecutiveCalls(false, '1');
        $this->cache->expects($this->once())->method('save')->with('1', 'aicore_gateway_notice_quota_exceeded', [], 3600);
        $this->notifier->expects($this->once())->method('addMajor');

        foreach ([1, 2] as $_) {
            try {
                $this->client->run('insight/clv', []);
            } catch (NonRetryableException) {
            }
        }
    }

    public function testNoNotificationForOrdinaryErrors(): void
    {
        $this->http->method('send')->willReturn($this->response(422, ['error' => ['code' => 'validation_failed', 'message' => 'x']]));
        $this->notifier->expects($this->never())->method('addMajor');

        $this->expectException(NonRetryableException::class);
        $this->client->run('insight/clv', []);
    }

    private function clientWith(LaminasClientFactory $factory): Client
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getGatewayUrl')->willReturn('https://api.ws.test');
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.example.com/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new Client(
            $factory,
            new Json(),
            $config,
            new Sanitizer(),
            $storeManager,
            $this->aiLog,
            $this->notifier,
            $this->cache,
            $this->createMock(LoggerInterface::class)
        );
    }
}
