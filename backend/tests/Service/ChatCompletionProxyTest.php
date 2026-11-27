<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ApiKey;
use App\Entity\ModelConfig;
use App\Entity\Provider;
use App\Repository\ProviderRepository;
use App\Service\ChatCompletionProxy;
use App\Service\Candidate;
use App\Service\KeyCipher;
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

final class ChatCompletionProxyTest extends TestCase
{
    private KeyCipher $cipher;

    protected function setUp(): void
    {
        $this->cipher = new KeyCipher('test-secret');
    }

    public function testUsesFirstKeyAndStoresRateLimit(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);

        $proxy = $this->proxy([$candidate], [
            new MockResponse(json_encode(['ok' => true]), [
                'http_code' => 200,
                'response_headers' => [
                    'content-type' => 'application/json',
                    'x-ratelimit-remaining' => '25',
                    'x-ratelimit-reset' => '60',
                ],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true], json_decode((string) $response->getContent(), true));
        self::assertSame(25, $key->getRateLimitRemaining());
        self::assertNotNull($key->getLastUsedAt());
        self::assertNotNull($key->getRateLimitReset());
        self::assertFalse($key->isExhausted());
    }

    public function testZeroRemainingWithoutResetKeepsKeyRecoverable(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);

        $proxy = $this->proxy([$candidate], [
            new MockResponse(json_encode(['ok' => true]), [
                'http_code' => 200,
                'response_headers' => [
                    'content-type' => 'application/json',
                    'x-ratelimit-remaining' => '0',
                ],
            ]),
        ]);

        $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(0, $key->getRateLimitRemaining());
        // Провайдер не прислал время сброса — ключ всё равно не должен
        // «застрять» недоступным навсегда.
        self::assertNotNull($key->getRateLimitReset());
        self::assertFalse($key->isAvailable());
    }

    public function test429MarksKeyExhaustedAndTriesNextKey(): void
    {
        $first = $this->apiKey('key-1');
        $second = $this->apiKey('key-2');
        $candidate = $this->candidate('Provider A', [$first, $second]);

        $proxy = $this->proxy([$candidate], [
            new MockResponse('{"error":"rate limit"}', [
                'http_code' => 429,
                'response_headers' => ['retry-after' => '30'],
            ]),
            new MockResponse(json_encode(['used' => 'key-2']), [
                'http_code' => 200,
                'response_headers' => ['x-ratelimit-remaining' => '5'],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['used' => 'key-2'], json_decode((string) $response->getContent(), true));

        self::assertTrue($first->isExhausted());
        self::assertSame(0, $first->getRateLimitRemaining());
        self::assertNotNull($first->getRateLimitReset());
        self::assertFalse($second->isExhausted());
        self::assertSame(5, $second->getRateLimitRemaining());
    }

    /**
     * Token Harbor отвечает 429, который относится только к одной модели:
     * "... is limited for this account ... Other models on /v1/models are
     * unaffected." Такой лимит не должен выключать ключ целиком.
     */
    public function testModelScoped429DoesNotExhaustKeyAndTriesNextKey(): void
    {
        $first = $this->apiKey('key-1');
        $second = $this->apiKey('key-2');
        $candidate = $this->candidate('Provider A', [$first, $second], 'deepseek-v4.1-flash');

        $proxy = $this->proxy([$candidate], [
            new MockResponse($this->modelScopedLimitBody('deepseek-v4.1-flash'), [
                'http_code' => 429,
                'response_headers' => ['retry-after' => '3600'],
            ]),
            new MockResponse(json_encode(['used' => 'key-2']), [
                'http_code' => 200,
                'response_headers' => ['x-ratelimit-remaining' => '5'],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['used' => 'key-2'], json_decode((string) $response->getContent(), true));

        // Первый ключ не выключен для других моделей.
        self::assertFalse($first->isExhausted());
        self::assertTrue($first->isAvailable());
        // Модель не в кулдауне: у второго ключа она работает.
        self::assertNull($candidate->modelConfig->getUnavailableUntil());
        self::assertSame(5, $second->getRateLimitRemaining());
    }

    public function testModelScoped429OnAllKeysPutsModelInCooldown(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key], 'deepseek-v4.1-flash');

        $proxy = $this->proxy([$candidate], [
            new MockResponse($this->modelScopedLimitBody('deepseek-v4.1-flash'), [
                'http_code' => 429,
                // Грубый заголовок на час, в теле — «retry in about 30 seconds».
                'response_headers' => ['retry-after' => '3600'],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(429, $response->getStatusCode());
        self::assertFalse($key->isExhausted());
        self::assertTrue($key->isAvailable());

        $until = $candidate->modelConfig->getUnavailableUntil();
        self::assertNotNull($until);

        // Кулдаун берём из точной подсказки в теле (~30 с), а не из Retry-After.
        $diff = $until->getTimestamp() - time();
        self::assertGreaterThan(0, $diff);
        self::assertLessThanOrEqual(120, $diff);
    }

    public function testFailsOverToNextProviderWhenAllKeysExhausted(): void    {
        $keyA1 = $this->apiKey('key-a-1');
        $keyA2 = $this->apiKey('key-a-2');
        $keyB = $this->apiKey('key-b-1');

        $providerA = $this->candidate('Provider A', [$keyA1, $keyA2], 'model-a');
        $providerB = $this->candidate('Provider B', [$keyB], 'model-b');

        $proxy = $this->proxy([$providerA, $providerB], [
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('', ['http_code' => 429]),
            new MockResponse(json_encode(['provider' => 'B']), ['http_code' => 200]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"provider":"B"}', $response->getContent());
        self::assertTrue($keyA1->isExhausted());
        self::assertTrue($keyA2->isExhausted());
        self::assertFalse($keyB->isExhausted());
    }

    public function testFailsOverWhenProviderReportsUpstreamRejection(): void
    {
        $keyA = $this->apiKey('key-a');
        $keyB = $this->apiKey('key-b');

        $providerA = $this->candidate('Provider A', [$keyA], 'model-a');
        $providerB = $this->candidate('Provider B', [$keyB], 'model-b');

        $proxy = $this->proxy([$providerA, $providerB], [
            new MockResponse('{"error":{"message":"Upstream service rejected the request.","type":"invalid_request_error","param":"","code":"upstream_rejected"}}', [
                'http_code' => 404,
                'response_headers' => ['content-type' => 'application/json'],
            ]),
            new MockResponse('{"provider":"B"}', ['http_code' => 200]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"provider":"B"}', $response->getContent());
        // Ошибка апстрима — не повод помечать ключ исчерпанным.
        self::assertFalse($keyA->isExhausted());
        self::assertFalse($keyB->isExhausted());
    }

    public function testReturns502WhenAllProvidersReportUpstreamRejection(): void
    {
        $key = $this->apiKey('key-1');
        $proxy = $this->proxy([$this->candidate('Provider A', [$key])], [
            new MockResponse('{"error":{"message":"Upstream service rejected the request.","type":"invalid_request_error","param":"","code":"upstream_rejected"}}', [
                'http_code' => 404,
                'response_headers' => ['content-type' => 'application/json'],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('provider_error', $body['error']['code']);
        self::assertSame('Upstream service rejected the request.', $body['error']['message']);
    }

    public function test502DisablesProviderForAnHourAndFailsOver(): void
    {
        $keyA = $this->apiKey('key-a');
        $keyB = $this->apiKey('key-b');

        $providerA = $this->candidate('Provider A', [$keyA], 'model-a');
        $providerB = $this->candidate('Provider B', [$keyB], 'model-b');

        $proxy = $this->proxy([$providerA, $providerB], [
            // 502: повторять запрос или пробовать другой ключ бессмысленно.
            new MockResponse('bad gateway', ['http_code' => 502]),
            new MockResponse(json_encode(['provider' => 'B']), ['http_code' => 200]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"provider":"B"}', $response->getContent());
        self::assertSame('Provider B', $response->headers->get('X-Llgw-Provider'));

        $until = $providerA->provider->getUnavailableUntil();
        self::assertNotNull($until);

        $diff = $until->getTimestamp() - time();
        self::assertGreaterThanOrEqual(3590, $diff);
        self::assertLessThanOrEqual(3610, $diff);

        self::assertFalse($providerA->provider->isAvailable(new \DateTimeImmutable('+30 minutes')));
        self::assertTrue($providerA->provider->isAvailable(new \DateTimeImmutable('+61 minutes')));
    }

    public function testReturns429WhenEverythingIsExhausted(): void
    {
        $key = $this->apiKey('key-1');
        $proxy = $this->proxy([$this->candidate('Provider A', [$key])], [
            new MockResponse('', ['http_code' => 429]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('all_providers_exhausted', $body['error']['code']);
    }

    public function testRetriesOn500BeforeTryingNextKey(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);

        $proxy = $this->proxy([$candidate], [
            new MockResponse('', ['http_code' => 500]),
            new MockResponse(json_encode(['retried' => true]), ['http_code' => 200]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['retried' => true], json_decode((string) $response->getContent(), true));
        self::assertFalse($key->isExhausted());
    }

    public function testModelGoesIntoCooldownAfterRepeatedProviderFailures(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);

        $responses = [];
        for ($i = 0; $i < 6; $i++) {
            $responses[] = new MockResponse('{"error":"boom"}', ['http_code' => 500]);
        }

        $proxy = $this->proxy([$candidate], $responses);

        for ($i = 0; $i < 3; $i++) {
            $proxy->handle($this->payload(), 'auto', false);
        }

        // Один запрос = один сбой, несмотря на retry и ключи.
        self::assertSame(3, $candidate->modelConfig->getConsecutiveFailures());
        self::assertNotNull($candidate->modelConfig->getUnavailableUntil());
        self::assertFalse($candidate->modelConfig->isAvailable());
    }

    public function testFailedProbeAfterCooldownReentersCooldown(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);
        $candidate->modelConfig
            ->setConsecutiveFailures(3)
            ->setUnavailableUntil(new \DateTimeImmutable('-1 second'));

        $proxy = $this->proxy([$candidate], [
            new MockResponse('', ['http_code' => 500]),
            new MockResponse('', ['http_code' => 500]),
        ]);

        $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(4, $candidate->modelConfig->getConsecutiveFailures());
        self::assertFalse($candidate->modelConfig->isAvailable());
    }

    public function testSuccessResetsModelFailureCounter(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);

        $proxy = $this->proxy([$candidate], [
            new MockResponse('', ['http_code' => 500]),
            new MockResponse('', ['http_code' => 500]),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $failed = $proxy->handle($this->payload(), 'auto', false);
        self::assertSame(500, $failed->getStatusCode());
        self::assertSame(1, $candidate->modelConfig->getConsecutiveFailures());

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $candidate->modelConfig->getConsecutiveFailures());
        self::assertNull($candidate->modelConfig->getUnavailableUntil());
        self::assertTrue($candidate->modelConfig->isAvailable());
    }

    public function testNoCandidatesReturns503(): void
    {
        $proxy = $this->proxy([], []);

        $response = $proxy->handle($this->payload(), 'unknown-model', false);
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('no_provider_available', $body['error']['code']);
    }

    public function testConfiguredModelWithoutAvailableKeysReturns429(): void
    {
        $router = new class($this->createMock(ProviderRepository::class)) extends RouterService {
            public array $mockCandidates = [];

            public bool $mockConfigured = true;

            public function findCandidates(?string $modelName, bool $requireStreaming = false, ?\DateTimeImmutable $now = null): array
            {
                return $this->mockCandidates;
            }

            public function hasConfiguredModel(?string $modelName, bool $requireStreaming = false): bool
            {
                return $this->mockConfigured;
            }
        };

        $client = new MockHttpClient([]);
        $proxy = new ChatCompletionProxy(
            $router,
            new UpstreamClient($client, $this->cipher, 30, $this->requestLogger()),
            new RateLimitParser(),
            $client,
            $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
            $this->requestLogger(),
        );

        $response = $proxy->handle($this->payload(), 'gpt-4o', false);
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('all_providers_exhausted', $body['error']['code']);
    }

    public function testPassesUpstreamXHeadersAndAddsOwnHeaders(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key], 'real-model');

        $proxy = $this->proxy([$candidate], [
            new MockResponse(json_encode(['ok' => true]), [
                'http_code' => 200,
                'response_headers' => [
                    'content-type' => 'application/json',
                    'x-request-id' => 'req-123',
                    'x-ratelimit-remaining' => '25',
                    'retry-after' => '30',
                    'x-powered-by' => 'upstream-runtime',
                    // Попытка подделать наши заголовки не должна проходить.
                    'x-llgw-provider' => 'spoofed',
                    'x-llgw-model' => 'spoofed-model',
                ],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame('req-123', $response->headers->get('X-Request-Id'));
        self::assertSame('25', $response->headers->get('X-RateLimit-Remaining'));
        // Пробрасываются только X-*: прочие заголовки провайдера не утекают.
        self::assertNull($response->headers->get('Retry-After'));
        self::assertFalse($response->headers->has('X-Powered-By'));
        self::assertSame('Provider A', $response->headers->get('X-Llgw-Provider'));
        self::assertSame('real-model', $response->headers->get('X-Llgw-Model'));
    }

    public function testPassesHeadersForProviderErrorResponse(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key], 'real-model');

        $proxy = $this->proxy([$candidate], [
            new MockResponse('{"error":"bad request"}', [
                'http_code' => 400,
                'response_headers' => [
                    'content-type' => 'application/json',
                    'x-request-id' => 'req-400',
                ],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', false);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('req-400', $response->headers->get('X-Request-Id'));
        self::assertSame('Provider A', $response->headers->get('X-Llgw-Provider'));
        self::assertSame('real-model', $response->headers->get('X-Llgw-Model'));
    }

    public function testStreamResponseKeepsUpstreamHeaders(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key], 'real-model');

        $proxy = $this->proxy([$candidate], [
            new MockResponse("data: {\"ok\":true}\n\ndata: [DONE]\n\n", [
                'http_code' => 200,
                'response_headers' => [
                    'content-type' => 'text/event-stream',
                    'x-ratelimit-remaining' => '9',
                ],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', true);

        self::assertSame('9', $response->headers->get('X-RateLimit-Remaining'));
        self::assertSame('Provider A', $response->headers->get('X-Llgw-Provider'));
        self::assertSame('real-model', $response->headers->get('X-Llgw-Model'));

        ob_start();
        $response->sendContent();
        $streamed = (string) ob_get_clean();

        // Первый чанк вычитывается при «заглядывании» в поток и не должен теряться.
        self::assertStringContainsString('data: {"ok":true}', $streamed);
        self::assertStringContainsString('data: [DONE]', $streamed);
    }

    public function testStreamingErrorResponseDoesNotReadBodyTwice(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key], 'real-model');

        // При stream=true клиент создаётся с buffer=false: повторный
        // getContent() бросает "Cannot get the content of the response twice".
        $proxy = $this->proxy([$candidate], [
            new MockResponse('{"error":"bad request"}', [
                'http_code' => 400,
                'response_headers' => ['content-type' => 'application/json'],
            ]),
        ]);

        $response = $proxy->handle($this->payload(), 'auto', true);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('{"error":"bad request"}', $response->getContent());
        self::assertSame('Provider A', $response->headers->get('X-Llgw-Provider'));
    }

    public function test429UsesExactResetTimeFromResponseBody(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);

        $base = new \DateTimeImmutable('+3 hours', new \DateTimeZone('UTC'));
        $expected = $base->setTime((int) $base->format('H'), (int) $base->format('i'), 0);

        $message = sprintf(
            'Your next rolling 7-day period starts on %s at %s UTC.',
            $expected->format('j M Y'),
            $expected->format('H:i'),
        );

        $proxy = $this->proxy([$candidate], [
            new MockResponse(json_encode([
                'error' => ['message' => $message, 'code' => 'free_tier_limit_reached'],
            ]), [
                'http_code' => 429,
                // Заголовок даёт грубый час, тело — точное время через ~3 часа.
                'response_headers' => ['retry-after' => '3600'],
            ]),
        ]);

        $proxy->handle($this->payload(), 'auto', false);

        self::assertTrue($key->isExhausted());
        self::assertNotNull($key->getRateLimitReset());
        self::assertSame($expected->getTimestamp(), $key->getRateLimitReset()->getTimestamp());
    }

    public function test429KeepsLaterRetryAfterWhenBodySuggestsEarlierReset(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);

        $soon = new \DateTimeImmutable('+10 minutes', new \DateTimeZone('UTC'));

        $proxy = $this->proxy([$candidate], [
            new MockResponse(json_encode([
                'error' => ['message' => 'Rate limit exceeded, resets on ' . $soon->format('j M Y') . ' at ' . $soon->format('H:i') . ' UTC'],
            ]), [
                'http_code' => 429,
                'response_headers' => ['retry-after' => '7200'],
            ]),
        ]);

        $proxy->handle($this->payload(), 'auto', false);

        $diff = ($key->getRateLimitReset()?->getTimestamp() ?? 0) - time();
        // Retry-After (2 часа) позже, чем подсказка в теле, — ждём 2 часа.
        self::assertGreaterThanOrEqual(7190, $diff);
        self::assertLessThanOrEqual(7210, $diff);
    }

    public function testRewritesModelForAutoRouting()
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key], 'real-model');

        $captured = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'body' => $options['body'] ?? ''];

            return new MockResponse(json_encode(['ok' => true]), ['http_code' => 200]);
        });

        $proxy = $this->proxy([$candidate], [], $client);
        $proxy->handle($this->payload('auto'), 'auto', false);

        self::assertNotNull($captured);
        self::assertSame('POST', $captured['method']);
        self::assertSame('https://provider-a.example.com/v1/chat/completions', $captured['url']);

        $body = json_decode($captured['body'], true);
        // При model=auto клиенту вернулось бы "auto", провайдеру уходит реальное имя.
        self::assertSame('real-model', $body['model']);
        self::assertNotNull($key->getLastUsedAt());
    }

    public function testAppliesProviderReasoningPolicy(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key], 'gpt-4o', ReasoningPolicy::MODE_OPENROUTER);

        $captured = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['body' => $options['body'] ?? ''];

            return new MockResponse(json_encode(['ok' => true]), ['http_code' => 200]);
        });

        $proxy = $this->proxy([$candidate], [], $client);
        $proxy->handle($this->payload('auto', ['reasoning_effort' => 'high']), 'auto', false);

        $body = json_decode($captured['body'], true);

        // OpenRouter-диалект: reasoning_effort клиента заменён на reasoning.enabled=false.
        self::assertSame(['enabled' => false], $body['reasoning']);
        self::assertArrayNotHasKey('reasoning_effort', $body);
    }

    public function testLeavesReasoningUntouchedWithoutPolicy(): void
    {
        $key = $this->apiKey('key-1');
        $candidate = $this->candidate('Provider A', [$key]);

        $captured = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['body' => $options['body'] ?? ''];

            return new MockResponse(json_encode(['ok' => true]), ['http_code' => 200]);
        });

        $proxy = $this->proxy([$candidate], [], $client);
        $proxy->handle($this->payload('auto', ['reasoning_effort' => 'high']), 'auto', false);

        $body = json_decode($captured['body'], true);

        self::assertSame('high', $body['reasoning_effort']);
        self::assertArrayNotHasKey('reasoning', $body);
    }

    /**
     * @param Candidate[] $candidates
     * @param MockResponse[] $responses
     */
    private function proxy(array $candidates, array $responses, ?MockHttpClient $client = null): ChatCompletionProxy
    {
        $router = new class($this->createMock(ProviderRepository::class)) extends RouterService {
            /** @var Candidate[] */
            public array $mockCandidates = [];

            public bool $mockConfigured = false;

            public function findCandidates(?string $modelName, bool $requireStreaming = false, ?\DateTimeImmutable $now = null): array
            {
                return $this->mockCandidates;
            }

            public function hasConfiguredModel(?string $modelName, bool $requireStreaming = false): bool
            {
                return $this->mockConfigured;
            }
        };
        $router->mockCandidates = $candidates;

        $client ??= new MockHttpClient($responses);

        return new ChatCompletionProxy(
            $router,
            new UpstreamClient($client, $this->cipher, 30, $this->requestLogger()),
            new RateLimitParser(),
            $client,
            $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
            $this->requestLogger(),
        );
    }

    /** @param ApiKey[] $keys */
    private function candidate(
        string $providerName,
        array $keys,
        string $model = 'gpt-4o',
        ?string $reasoningMode = null,
        ?array $reasoningParams = null,
    ): Candidate {
        $provider = (new Provider())
            ->setName($providerName)
            ->setBaseUrl('https://' . strtolower(str_replace(' ', '-', $providerName)) . '.example.com')
            ->setPriority(1)
            ->setReasoningMode($reasoningMode)
            ->setReasoningParams($reasoningParams);

        $modelConfig = (new ModelConfig())->setModelName($model);

        foreach ($keys as $key) {
            $provider->addApiKey($key);
        }

        return new Candidate($provider, $modelConfig, $keys);
    }

    private function apiKey(string $plain): ApiKey
    {
        $key = new ApiKey();
        $this->cipher->apply($key, $plain);

        return $key;
    }

    private function modelScopedLimitBody(string $model): string
    {
        return (string) json_encode([
            'error' => [
                'message' => sprintf(
                    '%s is limited for this account for now because recent requests were declined on content-policy grounds, and the shared allowance for such accounts is used up for this minute. Please retry in about 30 seconds. Other models on /v1/models are unaffected.',
                    $model,
                ),
                'type' => 'rate_limit_exceeded',
                'code' => 'rate_limit_exceeded',
            ],
        ]);
    }

    /**
     * Логгер с заглушкой EntityManager: записи в БД не происходят,
     * но код логирования выполняется целиком.
     */
    private function requestLogger(): RequestLogger
    {
        return new RequestLogger($this->createMock(EntityManagerInterface::class), new NullLogger());
    }

    /** @return array<string, mixed> */
    private function payload(string $model = 'auto', array $extra = []): array
    {
        return $extra + [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ];
    }
}
