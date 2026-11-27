<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiKey;
use App\Entity\Provider;
use App\Repository\ProviderRepository;

/**
 * Логика выбора провайдера/модели/ключа.
 *
 * Сортировка кандидатов (по возрастанию, меньше = выше):
 *   1) глобальный приоритет провайдера;
 *   2) приоритет модели у провайдера;
 *   3) наименьший rate_limit_remaining (неизвестное значение — в конце).
 *
 * Внутри одного провайдера ключи упорядочены по порядку создания (старейший
 * первым) и не пересортировываются после использования: трафик идёт в один
 * ключ, пока у него не кончится лимит, и только затем переключается на
 * следующий. После сброса лимита старейший ключ снова становится основным.
 */
class RouterService
{
    public function __construct(
        private ProviderRepository $providerRepository,
    ) {
    }

    /**
     * @param string|null $modelName null = любая модель (режим "auto")
     *
     * @return Candidate[]
     */
    public function findCandidates(?string $modelName, bool $requireStreaming = false, ?\DateTimeImmutable $now = null): array
    {
        return $this->buildCandidates(
            $this->providerRepository->findActiveWithDetails(),
            $modelName,
            $requireStreaming,
            $now,
        );
    }

    /**
     * Чистая функция без обращения к БД — удобно тестировать.
     *
     * @param Provider[] $providers
     *
     * @return Candidate[]
     */
    public function buildCandidates(array $providers, ?string $modelName, bool $requireStreaming = false, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $candidates = [];

        foreach ($providers as $provider) {
            if (!$provider->isActive()) {
                continue;
            }

            // Провайдер в кулдауне (например, после 502) временно исключён
            // из пула, пока не истечёт unavailable_until.
            if (!$provider->isAvailable($now)) {
                continue;
            }

            // Провайдер без единого доступного ключа не рассматривается вовсе:
            // failover на другого провайдера произойдёт сразу.
            $keys = $this->availableKeys($provider, $now);
            if ($keys === []) {
                continue;
            }

            foreach ($provider->getModelConfigs() as $modelConfig) {
                if ($modelName !== null && $modelConfig->getModelName() !== $modelName) {
                    continue;
                }

                if ($requireStreaming && !$modelConfig->supportsStreaming()) {
                    continue;
                }

                // Модель в кулдауне после серии ошибок провайдера: пропускаем,
                // пока не истечёт unavailable_until.
                if (!$modelConfig->isAvailable($now)) {
                    continue;
                }

                $candidates[] = new Candidate($provider, $modelConfig, $keys);
            }
        }

        usort($candidates, static function (Candidate $a, Candidate $b): int {
            $byPriority = [$a->provider->getPriority(), $a->modelConfig->getPriority()]
                <=> [$b->provider->getPriority(), $b->modelConfig->getPriority()];

            if ($byPriority !== 0) {
                return $byPriority;
            }

            return self::remainingRank($a) <=> self::remainingRank($b);
        });

        return $candidates;
    }

    /**
     * Доступные ключи провайдера в порядке предпочтения: старейший первым.
     *
     * Порядок намеренно не зависит от last_used_at, иначе каждый успешный
     * запрос «ротировал» бы ключи. Здесь нужен «липкий» выбор: работаем
     * одним ключом, пока он доступен, затем переходим к следующему.
     *
     * @return ApiKey[]
     */
    public function availableKeys(Provider $provider, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();

        $keys = array_values(array_filter(
            $provider->getApiKeys()->toArray(),
            static fn (ApiKey $key): bool => $key->isAvailable($now),
        ));

        usort($keys, static function (ApiKey $a, ApiKey $b): int {
            // Ключи, созданные в одну секунду, различаем по id: порядок
            // должен быть стабильным между запросами, иначе «основной»
            // ключ будет прыгать.
            return [$a->getCreatedAt(), (string) $a->getId()]
                <=> [$b->getCreatedAt(), (string) $b->getId()];
        });

        return $keys;
    }

    public function hasAvailableKey(Provider $provider, ?\DateTimeImmutable $now = null): bool
    {
        return $this->availableKeys($provider, $now) !== [];
    }

    /**
     * Есть ли вообще настроенная модель (без учёта доступности ключей)?
     * Нужно, чтобы отличить «модель неизвестна» (503) от «все ключи исчерпаны» (429).
     */
    public function hasConfiguredModel(?string $modelName, bool $requireStreaming = false): bool
    {
        foreach ($this->providerRepository->findActiveWithDetails() as $provider) {
            foreach ($provider->getModelConfigs() as $modelConfig) {
                if ($modelName !== null && $modelConfig->getModelName() !== $modelName) {
                    continue;
                }

                if ($requireStreaming && !$modelConfig->supportsStreaming()) {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Неизвестный лимит (-1) при равенстве приоритетов считаем худшим вариантом.
     */
    private static function remainingRank(Candidate $candidate): int
    {
        $remaining = null;
        foreach ($candidate->keys as $key) {
            $value = $key->getRateLimitRemaining();
            if ($value < 0) {
                continue;
            }
            $remaining = $remaining === null ? $value : min($remaining, $value);
        }

        return $remaining ?? PHP_INT_MAX;
    }
}
