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

    public function testKeysAreOrderedByCreationAndExhaustedAreSkipped(): void
    {
        $provider = $this->provider('p', 1);
        $provider->addModelConfig($this->model('gpt-4o'));

        $oldest = $this->key(new \DateTimeImmutable('-3 hours'));
        $middle = $this->key(new \DateTimeImmutable('-2 hours'));
        $newest = $this->key(new \DateTimeImmutable('-1 hour'));
        $exhausted = $this->key(new \DateTimeImmutable('-4 hours'))->setIsExhausted(true);

        // Порядок добавления намеренно перемешан: он не должен влиять на выбор.
        $provider->addApiKey($newest);
        $provider->addApiKey($exhausted);
        $provider->addApiKey($oldest);
        $provider->addApiKey($middle);

        $candidates = $this->router->buildCandidates([$provider], 'gpt-4o');

        self::assertSame([$oldest, $middle, $newest], $candidates[0]->keys);
    }

    public function testUsageDoesNotChangeKeyOrder(): void
    {
        $provider = $this->provider('p', 1);
        $provider->addModelConfig($this->model('gpt-4o'));

        $primary = $this->key(new \DateTimeImmutable('-2 hours'));
        $secondary = $this->key(new \DateTimeImmutable('-1 hour'));

        $provider->addApiKey($secondary);
        $provider->addApiKey($primary);

        // Имитируем успешный запрос через основной ключ.
        $primary->touch();

        $candidates = $this->router->buildCandidates([$provider], 'gpt-4o');

        // Раньше (сортировка по last_used_at) ключ уезжал в конец, теперь — нет.
        self::assertSame([$primary, $secondary], $candidates[0]->keys);
    }

    public function testPrimaryKeyIsSkippedUntilItsLimitResets(): void
    {
        $provider = $this->provider('p', 1);
        $provider->addModelConfig($this->model('gpt-4o'));

        $primary = $this->key(new \DateTimeImmutable('-2 hours'));
        $secondary = $this->key(new \DateTimeImmutable('-1 hour'));

        $provider->addApiKey($primary);
        $provider->addApiKey($secondary);

        $primary
            ->setIsExhausted(true)
            ->setRateLimitRemaining(0)
            ->setRateLimitReset(new \DateTimeImmutable('+1 hour'));

        $beforeReset = $this->router->buildCandidates([$provider], 'gpt-4o');
        self::assertSame([$secondary], $beforeReset[0]->keys);

        // Окно сброса прошло — снова работаем основным ключом.
        $afterReset = $this->router->buildCandidates(
            [$provider],
            'gpt-4o',
            false,
            new \DateTimeImmutable('+2 hours'),
        );
        self::assertSame([$primary, $secondary], $afterReset[0]->keys);
    }

    public function testKeysCreatedAtTheSameTimeHaveStableOrder(): void
    {
        $createdAt = new \DateTimeImmutable('-1 hour');
        $first = $this->key($createdAt);
        $second = $this->key($createdAt);

        $forward = $this->provider('forward', 1);
        $forward->addModelConfig($this->model('gpt-4o'));
        $forward->addApiKey($first);
        $forward->addApiKey($second);

        $backward = $this->provider('backward', 1);
        $backward->addModelConfig($this->model('gpt-4o'));
        $backward->addApiKey($second);
        $backward->addApiKey($first);

        $firstOrder = $this->router->availableKeys($forward);
        $secondOrder = $this->router->availableKeys($backward);

        // Тай-брейк по id: порядок не зависит от порядка в коллекции Doctrine
        // и не меняется между запросами.
        self::assertCount(2, $firstOrder);
        self::assertSame($firstOrder, $secondOrder);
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

    public function testProviderInCooldownIsSkippedUntilItExpires(): void
    {
        $cooling = $this->provider('cooling', 1)
            ->setUnavailableUntil(new \DateTimeImmutable('+1 hour'));
        $cooling->addModelConfig($this->model('gpt-4o'));
        $cooling->addApiKey($this->key());

        $good = $this->provider('good', 2);
        $good->addModelConfig($this->model('gpt-4o'));
        $good->addApiKey($this->key());

        $candidates = $this->router->buildCandidates([$cooling, $good], 'gpt-4o');

        self::assertCount(1, $candidates);
        self::assertSame('good', $candidates[0]->provider->getName());

        // Кулдаун истёк — провайдер снова участвует в роутинге.
        $cooling->setUnavailableUntil(new \DateTimeImmutable('-1 second'));

        $candidates = $this->router->buildCandidates([$cooling, $good], 'gpt-4o');

        self::assertCount(2, $candidates);
        self::assertSame('cooling', $candidates[0]->provider->getName());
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

    private function key(?\DateTimeImmutable $createdAt = null): ApiKey
    {
        $key = new ApiKey();

        if ($createdAt !== null) {
            $key->setCreatedAt($createdAt);
        }

        return $key;
    }
}
