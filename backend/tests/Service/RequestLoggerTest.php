<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ApiKey;
use App\Entity\Provider;
use App\Entity\RequestLog;
use App\Service\KeyCipher;
use App\Service\RequestLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RequestLoggerTest extends TestCase
{
    private EntityManagerInterface $entityManager;

    /** @var RequestLog|null */
    private ?RequestLog $captured = null;

    protected function setUp(): void
    {
        $this->captured = null;
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            self::assertInstanceOf(RequestLog::class, $entity);
            $this->captured = $entity;
        });
    }

    public function testSuccessfulResponseKeepsStatusAndModelButDropsBody(): void
    {
        $this->logger()->log(
            $this->provider(),
            $this->apiKey('sk-test'),
            RequestLog::ACTION_CHAT,
            'gpt-4o',
            200,
            microtime(true),
            false,
            null,
            '{"huge":"successful payload"}',
        );

        $log = $this->captured;
        self::assertNotNull($log);
        self::assertSame(200, $log->getStatusCode());
        self::assertSame('gpt-4o', $log->getModelName());
        self::assertSame(RequestLog::ACTION_CHAT, $log->getAction());
        self::assertSame('*******', $log->getKeyPreview());
        self::assertFalse($log->isFailure());
        self::assertNull($log->getResponseBody());
        self::assertNull($log->getError());
    }

    public function testFailedResponseStoresBody(): void
    {
        $this->logger()->log(
            $this->provider(),
            null,
            RequestLog::ACTION_CHAT,
            'gpt-4o',
            500,
            microtime(true),
            false,
            null,
            '{"error":{"message":"boom"}}',
        );

        $log = $this->captured;
        self::assertNotNull($log);
        self::assertTrue($log->isFailure());
        self::assertSame('{"error":{"message":"boom"}}', $log->getResponseBody());
    }

    public function testTransportErrorKeepsErrorMessageWithoutStatus(): void
    {
        $this->logger()->log(
            $this->provider(),
            null,
            RequestLog::ACTION_CHAT,
            'gpt-4o',
            null,
            microtime(true),
            true,
            'Failed to connect to host',
        );

        $log = $this->captured;
        self::assertNotNull($log);
        self::assertNull($log->getStatusCode());
        self::assertSame('Failed to connect to host', $log->getError());
        self::assertTrue($log->isStream());
        self::assertTrue($log->isFailure());
    }

    public function testTruncatesTooLongBody(): void
    {
        $this->logger()->log(
            $this->provider(),
            null,
            RequestLog::ACTION_MODELS,
            null,
            503,
            microtime(true),
            false,
            null,
            str_repeat('x', 5000),
        );

        $log = $this->captured;
        self::assertNotNull($log);
        self::assertStringContainsString('обрезано', (string) $log->getResponseBody());
        self::assertLessThan(4200, mb_strlen((string) $log->getResponseBody()));
    }

    public function testDatabaseFailureDoesNotBreakRequest(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('flush')->willThrowException(new \RuntimeException('db is down'));

        $this->logger()->log(
            $this->provider(),
            null,
            RequestLog::ACTION_CHAT,
            'gpt-4o',
            200,
            microtime(true),
        );

        // Исключение проглочено: прокси не должен падать из-за лога.
        self::assertNull($this->captured);
    }

    private function logger(): RequestLogger
    {
        return new RequestLogger($this->entityManager, new NullLogger());
    }

    private function provider(): Provider
    {
        return (new Provider())->setName('Provider A')->setBaseUrl('https://provider-a.example.com');
    }

    private function apiKey(string $plain): ApiKey
    {
        $key = new ApiKey();
        (new KeyCipher('test-secret'))->apply($key, $plain);

        return $key;
    }
}
