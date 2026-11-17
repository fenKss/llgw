<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ApiKey;
use App\Entity\ModelConfig;
use App\Entity\Provider;
use App\Repository\ProviderRepository;
use App\Service\RouterService;
use PHPUnit\Framework\TestCase;

final class RouterServiceTest extends TestCase
{
    private RouterService $router;

    protected function setUp(): void
    {
        $this->router = new RouterService($this->createMock(ProviderRepository::class));
    }

    public function testSortsCandidatesByProviderPriorityThenModelPriority(): void
    {
        $providerLow = $this->provider('low', 1);
        $providerLow->addModelConfig($this->model('gpt-4o', 50));
        $providerLow->addApiKey($this->key());

        $providerHigh = $this->provider('high', 10);
        $providerHigh->addModelConfig($this->model('gpt-4o', 1));
        $providerHigh->addApiKey($this->key());

        $candidates = $this->router->buildCandidates([$providerHigh, $providerLow], 'gpt-4o');

        self::assertCount(2, $candidates);
        self::assertSame('low', $candidates[0]->provider->getName());
        self::assertSame('high', $candidates[1]->provider->getName());
    }

    public function testModelPriorityBreaksTieBetweenSameProviderPriority(): void
    {
        $first = $this->provider('first', 5);
        $first->addModelConfig($this->model('slow-model', 100));
        $first->addApiKey($this->key());

        $second = $this->provider('second', 5);
        $second->addModelConfig($this->model('fast-model', 10));
        $second->addApiKey($this->key());

        $candidates = $this->router->buildCandidates([$first, $second], null);

        self::assertSame('fast-model', $candidates[0]->modelName());
        self::assertSame('slow-model', $candidates[1]->modelName());
    }

    public function testInactiveProvidersAndProvidersWithoutKeysAreSkipped(): void
    {
        $inactive = $this->provider('inactive', 1)->setIsActive(false);
        $inactive->addModelConfig($this->model('gpt-4o'));
        $inactive->addApiKey($this->key());

        $noKeys = $this->provider('no-keys', 2);
        $noKeys->addModelConfig($this->model('gpt-4o'));

        $exhausted = $this->provider('exhausted', 3);
        $exhausted->addModelConfig($this->model('gpt-4o'));
        $exhausted->addApiKey($this->key()->setIsExhausted(true));

        $good = $this->provider('good', 4);
        $good->addModelConfig($this->model('gpt-4o'));
        $good->addApiKey($this->key());

        $candidates = $this->router->buildCandidates([$inactive, $noKeys, $exhausted, $good], 'gpt-4o');

        self::assertCount(1, $candidates);
        self::assertSame('good', $candidates[0]->provider->getName());
    }

    public function testFiltersByModelNameAndStreamingSupport(): void
    {
        $provider = $this->provider('p', 1);
        $provider->addModelConfig($this->model('gpt-4o'));
        $provider->addModelConfig($this->model('o1-mini'));
        $provider->addModelConfig($this->model('stream-only')->setSupportsStreaming(true));
        $provider->addApiKey($this->key());

        $plain = $this->router->buildCandidates([$provider], 'gpt-4o');
        self::assertCount(1, $plain);
        self::assertSame('gpt-4o', $plain[0]->modelName());

        $streaming = $this->router->buildCandidates([$provider], null, true);
        self::assertCount(1, $streaming);
        self::assertSame('stream-only', $streaming[0]->modelName());
    }

    public function testKeysAreOrderedByLastUsedAtAndExhaustedAreSkipped(): void
    {
        $provider = $this->provider('p', 1);
        $provider->addModelConfig($this->model('gpt-4o'));

        $fresh = $this->key();
        $usedLongAgo = $this->key()->setLastUsedAt(new \DateTimeImmutable('-1 hour'));
        $usedRecently = $this->key()->setLastUsedAt(new \DateTimeImmutable('-1 minute'));
        $exhausted = $this->key()->setIsExhausted(true);

        $provider->addApiKey($usedRecently);
        $provider->addApiKey($exhausted);
        $provider->addApiKey($fresh);
        $provider->addApiKey($usedLongAgo);

        $candidates = $this->router->buildCandidates([$provider], 'gpt-4o');

        // Ключи без last_used_at (null -> 0) идут первыми, затем по времени использования.
        self::assertSame([$fresh, $usedLongAgo, $usedRecently], $candidates[0]->keys);
    }

    public function testKeyBecomesAvailableAgainAfterRateLimitReset(): void
    {
        $provider = $this->provider('p', 1);
        $provider->addModelConfig($this->model('gpt-4o'));

        $exhausted = $this->key()
            ->setIsExhausted(true)
            ->setRateLimitRemaining(0)
            ->setRateLimitReset(new \DateTimeImmutable('-1 second'));

        $provider->addApiKey($exhausted);

        $candidates = $this->router->buildCandidates([$provider], 'gpt-4o');

        self::assertCount(1, $candidates);
        self::assertSame([$exhausted], $candidates[0]->keys);
    }

    public function testModelInCooldownIsSkippedUntilItExpires(): void
    {
        $provider = $this->provider('p', 1);
        $provider->addApiKey($this->key());

        $provider->addModelConfig(
            $this->model('cooling')->setUnavailableUntil(new \DateTimeImmutable('+5 minutes')),
        );

        self::assertSame([], $this->router->buildCandidates([$provider], null));
        self::assertSame([], $this->router->buildCandidates([$provider], 'cooling'));

        // Истёкший кулдаун — модель снова участвует в роутинге.
        $provider->addModelConfig(
            $this->model('expired')->setUnavailableUntil(new \DateTimeImmutable('-1 second')),
        );

        $candidates = $this->router->buildCandidates([$provider], 'expired');

        self::assertCount(1, $candidates);
        self::assertSame('expired', $candidates[0]->modelName());
    }

    public function testUnknownRemainingIsRankedAfterKnownRemaining(): void
    {
        $unknownProvider = $this->provider('unknown', 1);
        $unknownProvider->addModelConfig($this->model('gpt-4o'));
        $unknownProvider->addApiKey($this->key());

        $knownProvider = $this->provider('known', 1);
        $knownProvider->addModelConfig($this->model('gpt-4o'));
        $knownProvider->addApiKey($this->key()->setRateLimitRemaining(500));

        $candidates = $this->router->buildCandidates([$unknownProvider, $knownProvider], 'gpt-4o');

        self::assertSame('known', $candidates[0]->provider->getName());
        self::assertSame('unknown', $candidates[1]->provider->getName());
    }

    private function provider(string $name, int $priority): Provider
    {
        return (new Provider())
            ->setName($name)
            ->setBaseUrl('https://example.com')
            ->setPriority($priority);
    }

    private function model(string $name, int $priority = 100): ModelConfig
    {
        return (new ModelConfig())
            ->setModelName($name)
            ->setPriority($priority);
    }

    private function key(): ApiKey
    {
        return new ApiKey();
    }
}
