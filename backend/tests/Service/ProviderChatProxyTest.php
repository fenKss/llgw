<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ApiKey;
use App\Entity\Provider;
use App\Repository\ProviderRepository;
use App\Service\KeyCipher;
use App\Service\ProviderChatProxy;
use App\Service\RateLimitParser;
use App\Service\ReasoningPolicy;
use App\Service\RequestLogger;
use App\Service\RouterService;
use App\Service\UpstreamClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ProviderChatProxyTest extends TestCase
{
    private KeyCipher $cipher;

    protected function setUp(): void
    {
        $this->cipher = new KeyCipher('test-secret');
    }

    public function testSendsSelectedModelAndStoresRateLimit(): void
    {
        $key = $this->apiKey('key-1');
        $provider = $this->provider('Provider A', [$key]);

        $captured = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'body' => $options['body'] ?? ''];

            return new MockResponse(json_encode(['ok' => true]), [
                'http_code' => 200,
                'response_headers' => [
                    'content-type' => 'application/json',
                    'x-ratelimit-remaining' => '25',
                ],
            ]);
        });

        $response = $this->proxy($client)->handle(
            $provider,
            $this->payload('some-model'),
            'some-model',
            false,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"ok":true}', $response->getContent());
        self::assertSame(25, $key->getRateLimitRemaining());
        self::assertNotNull($key->getLastUsedAt());
        self::assertSame('Provider A', $response->headers->get('X-Llgw-Provider'));
        self::assertSame('some-model', $response->headers->get('X-Llgw-Model'));

        self::assertNotNull($captured);
        self::assertSame('POST', $captured['method']);
        self::assertSame('https://provider-a.example.com/v1/chat/completions', $captured['url']);
        self::assertSame('some-model', json_decode($captured['body'], true)['model']);
    }

    public function test429MarksKeyExhaustedAndTriesNextKey(): void
    {
        $first = $this->apiKey('key-1');
        $second = $this->apiKey('key-2');
        $provider = $this->provider('Provider A', [$first, $second]);

        $response = $this->proxy(new MockHttpClient([
            new MockResponse('{"error":"rate limit"}', [
                'http_code' => 429,
                'response_headers' => ['retry-after' => '30'],
            ]),
            new MockResponse('{"used":"key-2"}', ['http_code' => 200]),
        ]))->handle($provider, $this->payload('model-x'), 'model-x', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"used":"key-2"}', $response->getContent());
        self::assertTrue($first->isExhausted());
        self::assertNotNull($first->getRateLimitReset());
        self::assertFalse($second->isExhausted());
    }

    public function testModelScoped429DoesNotExhaustKey(): void
    {
        $first = $this->apiKey('key-1');
        $second = $this->apiKey('key-2');
        $provider = $this->provider('Provider A', [$first, $second]);

        $body = json_encode([
            'error' => [
                'message' => 'deepseek-v4.1-flash is limited for this account for now. '
                    . 'Other models on /v1/models are unaffected.',
                'code' => 'rate_limit_exceeded',
            ],
        ]);

        $response = $this->proxy(new MockHttpClient([
            new MockResponse((string) $body, [
                'http_code' => 429,
                'response_headers' => ['retry-after' => '3600'],
            ]),
            new MockResponse('{"used":"key-2"}', ['http_code' => 200]),
        ]))->handle($provider, $this->payload('deepseek-v4.1-flash'), 'deepseek-v4.1-flash', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($first->isExhausted());
        self::assertTrue($first->isAvailable());
    }

    public function testRetriesOn500ThenReturnsProviderError(): void
    {
        $key = $this->apiKey('key-1');
        $provider = $this->provider('Provider A', [$key]);

        $response = $this->proxy(new MockHttpClient([
            new MockResponse('', ['http_code' => 500]),
            new MockResponse('', ['http_code' => 500]),
        ]))->handle($provider, $this->payload('model-x'), 'model-x', false);

        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('provider_error', $body['error']['code']);
    }

    public function testProviderWithoutKeysReturns400(): void
    {
        $provider = $this->provider('Provider A', []);

        $response = $this->proxy(new MockHttpClient([]))->handle(
            $provider,
            $this->payload('model-x'),
            'model-x',
            false,
        );

        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('no_api_key', $body['error']['code']);
    }

    public function testAllKeysExhaustedReturns429(): void
    {
        $key = $this->apiKey('key-1')->setIsExhausted(true);
        $provider = $this->provider('Provider A', [$key]);

        $response = $this->proxy(new MockHttpClient([]))->handle(
            $provider,
            $this->payload('model-x'),
            'model-x',
            false,
        );

        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('all_keys_exhausted', $body['error']['code']);
    }

    private function proxy(MockHttpClient $client): ProviderChatProxy
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $requestLogger = new RequestLogger($entityManager, new NullLogger());

        return new ProviderChatProxy(
            new RouterService($this->createMock(ProviderRepository::class)),
            new UpstreamClient($client, $this->cipher, 30, $requestLogger),
            new RateLimitParser(),
            $client,
            $entityManager,
            $requestLogger,
            new ReasoningPolicy(),
            new NullLogger(),
        );
    }

    /** @param ApiKey[] $keys */
    private function provider(string $name, array $keys): Provider
    {
        $provider = (new Provider())
            ->setName($name)
            ->setBaseUrl('https://' . strtolower(str_replace(' ', '-', $name)) . '.example.com')
            ->setPriority(1);

        foreach ($keys as $key) {
            $provider->addApiKey($key);
        }

        return $provider;
    }

    private function apiKey(string $plain): ApiKey
    {
        $key = new ApiKey();
        $this->cipher->apply($key, $plain);

        return $key;
    }

    /** @return array<string, mixed> */
    private function payload(string $model): array
    {
        return [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ];
    }
}
