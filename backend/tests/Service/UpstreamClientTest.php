<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ApiKey;
use App\Entity\Provider;
use App\Service\KeyCipher;
use App\Service\RequestLogger;
use App\Service\UpstreamClient;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class UpstreamClientTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function baseUrlProvider(): iterable
    {
        yield 'корень OpenAI' => [
            'https://api.openai.com',
            'https://api.openai.com/v1/chat/completions',
        ];
        yield 'корень с trailing slash' => [
            'https://api.openai.com/',
            'https://api.openai.com/v1/chat/completions',
        ];
        yield 'OpenAI /v1' => [
            'https://api.openai.com/v1',
            'https://api.openai.com/v1/chat/completions',
        ];
        yield 'z.ai база /v4' => [
            'https://api.z.ai/api/paas/v4',
            'https://api.z.ai/api/paas/v4/chat/completions',
        ];
        yield 'z.ai полный endpoint' => [
            'https://api.z.ai/api/paas/v4/chat/completions',
            'https://api.z.ai/api/paas/v4/chat/completions',
        ];
        yield 'z.ai полный endpoint с trailing slash' => [
            'https://api.z.ai/api/paas/v4/chat/completions/',
            'https://api.z.ai/api/paas/v4/chat/completions',
        ];
        yield 'OpenRouter /api/v1' => [
            'https://openrouter.ai/api/v1',
            'https://openrouter.ai/api/v1/chat/completions',
        ];
        yield 'Google /v1beta/openai' => [
            'https://generativelanguage.googleapis.com/v1beta/openai',
            'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
        ];
        yield 'локальный сервер без /v1' => [
            'http://host.docker.internal:8001',
            'http://host.docker.internal:8001/v1/chat/completions',
        ];
        yield 'локальный сервер с /v1' => [
            'http://host.docker.internal:8001/v1',
            'http://host.docker.internal:8001/v1/chat/completions',
        ];
        yield 'полный endpoint во внутренней сети' => [
            'http://mock:9099/custom/chat/completions',
            'http://mock:9099/custom/chat/completions',
        ];
    }

    #[DataProvider('baseUrlProvider')]
    public function testResolvesChatCompletionsEndpoint(string $baseUrl, string $expected): void
    {
        $client = new UpstreamClient(new MockHttpClient(), new KeyCipher('test-secret'), 30, $this->requestLogger());
        $provider = (new Provider())->setName('test')->setBaseUrl($baseUrl);

        self::assertSame($expected, $client->endpoint($provider, '/chat/completions'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function modelsBaseUrlProvider(): iterable
    {
        yield 'корень OpenAI' => [
            'https://api.openai.com',
            'https://api.openai.com/v1/models',
        ];
        yield 'z.ai база /v4' => [
            'https://api.z.ai/api/paas/v4',
            'https://api.z.ai/api/paas/v4/models',
        ];
        yield 'z.ai полный endpoint' => [
            'https://api.z.ai/api/paas/v4/chat/completions',
            'https://api.z.ai/api/paas/v4/models',
        ];
        yield 'кастомный полный endpoint' => [
            'http://mock:9099/custom/chat/completions',
            'http://mock:9099/custom/models',
        ];
        yield 'локальный сервер без /v1' => [
            'http://host.docker.internal:8001',
            'http://host.docker.internal:8001/v1/models',
        ];
    }

    #[DataProvider('modelsBaseUrlProvider')]
    public function testResolvesModelsEndpoint(string $baseUrl, string $expected): void
    {
        $client = new UpstreamClient(new MockHttpClient(), new KeyCipher('test-secret'), 30, $this->requestLogger());
        $provider = (new Provider())->setName('test')->setBaseUrl($baseUrl);

        self::assertSame($expected, $client->endpoint($provider, '/models'));
    }

    public function testFetchModelsParsesOpenAiResponse(): void
    {
        $cipher = new KeyCipher('test-secret');
        $provider = (new Provider())->setName('test')->setBaseUrl('https://api.openai.com');
        $apiKey = (new ApiKey())->setProvider($provider);
        $cipher->apply($apiKey, 'sk-test');

        $http = new MockHttpClient(new MockResponse(json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'gpt-4o', 'owned_by' => 'openai'],
                ['id' => 'gpt-4o-mini'],
                ['id' => 'gpt-4o'],
                ['name' => 'legacy-model'],
                ['id' => '   '],
            ],
        ], \JSON_THROW_ON_ERROR)));

        $client = new UpstreamClient($http, $cipher, 30, $this->requestLogger());

        self::assertSame([
            ['id' => 'gpt-4o', 'owned_by' => 'openai'],
            ['id' => 'gpt-4o-mini', 'owned_by' => null],
            ['id' => 'legacy-model', 'owned_by' => null],
        ], $client->fetchModels($provider, $apiKey));
    }

    public function testFetchModelsRejectsUpstreamError(): void
    {
        $cipher = new KeyCipher('test-secret');
        $provider = (new Provider())->setName('test')->setBaseUrl('https://api.openai.com');
        $apiKey = (new ApiKey())->setProvider($provider);
        $cipher->apply($apiKey, 'sk-test');

        $http = new MockHttpClient(new MockResponse(
            '{"error":{"message":"invalid api key"}}',
            ['http_code' => 401],
        ));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 401');

        (new UpstreamClient($http, $cipher, 30, $this->requestLogger()))->fetchModels($provider, $apiKey);
    }

    /** Логгер с заглушкой EntityManager: код логирования выполняется, в БД ничего не пишется. */
    private function requestLogger(): RequestLogger
    {
        return new RequestLogger($this->createMock(EntityManagerInterface::class), new NullLogger());
    }
}
