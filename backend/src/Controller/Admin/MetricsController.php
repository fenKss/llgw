<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ApiKey;
use App\Entity\ModelConfig;
use App\Entity\Provider;
use App\Repository\ApiKeyRepository;
use App\Repository\ProviderRepository;
use App\Service\ApiPresenter;
use App\Service\RouterService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Сводка для Dashboard: состояние ключей и провайдеров, список моделей.
 */
class MetricsController
{
    public function __construct(
        private ProviderRepository $providerRepository,
        private ApiKeyRepository $apiKeyRepository,
        private ApiPresenter $presenter,
        private RouterService $router,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/admin/metrics', name: 'admin_metrics', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $providers = $this->providerRepository->findAllWithDetails();
        $keys = $this->apiKeyRepository->findAllWithProvider();

        // Ключи, у которых окно сброса уже прошло, снова доступны — снимаем
        // устаревший флаг exhausted, иначе Dashboard врёт про статус.
        $changed = false;
        foreach ($keys as $key) {
            /** @var ApiKey $key */
            $changed = $key->releaseExpiredLimit() || $changed;
        }
        if ($changed) {
            $this->entityManager->flush();
        }

        $statusCounts = ['green' => 0, 'yellow' => 0, 'red' => 0];
        $keyDetails = [];

        foreach ($keys as $key) {
            /** @var ApiKey $key */
            $status = $this->presenter->keyStatus($key);
            $statusCounts[$status]++;
            $keyDetails[] = $this->presenter->apiKey($key);
        }

        $availableKeys = count(array_filter($keys, static fn (ApiKey $key): bool => $key->isAvailable()));

        $providerStats = array_map(function (Provider $provider) use ($keys): array {
            $providerKeys = array_values(array_filter(
                $keys,
                static fn (ApiKey $key): bool => $key->getProvider() === $provider,
            ));

            $statuses = array_map(fn (ApiKey $key): string => $this->presenter->keyStatus($key), $providerKeys);
            $status = 'green';
            if ($statuses !== [] && count(array_filter($statuses, static fn (string $s): bool => $s !== 'green')) === count($statuses)) {
                $status = 'red';
            } elseif (in_array('yellow', $statuses, true) || in_array('red', $statuses, true)) {
                $status = 'yellow';
            }

            return [
                'id' => $provider->getId()->toRfc4122(),
                'name' => $provider->getName(),
                'priority' => $provider->getPriority(),
                'is_active' => $provider->isActive(),
                'is_available' => $provider->isAvailable(),
                'unavailable_until' => $provider->getUnavailableUntil()?->format(\DATE_ATOM),
                'models_count' => $provider->getModelConfigs()->count(),
                'keys_count' => count($providerKeys),
                'available_keys' => count(array_filter($providerKeys, static fn (ApiKey $key): bool => $key->isAvailable())),
                'status' => $status,
            ];
        }, $providers);

        $models = $this->aggregateModels($providers);

        return new JsonResponse([
            'providers' => [
                'total' => count($providers),
                'active' => count(array_filter($providers, static fn (Provider $provider): bool => $provider->isActive())),
            ],
            'models' => $models,
            'keys' => [
                'total' => count($keys),
                'available' => $availableKeys,
                'exhausted' => count(array_filter($keys, static fn (ApiKey $key): bool => $key->isExhausted())),
                'status' => $statusCounts,
            ],
            'provider_stats' => $providerStats,
            'keys_detail' => $keyDetails,
            'time' => (new \DateTimeImmutable())->format(\DATE_ATOM),
        ]);
    }

    /**
     * @param Provider[] $providers
     *
     * @return list<array<string, mixed>>
     */
    private function aggregateModels(array $providers): array
    {
        $models = [];

        foreach ($providers as $provider) {
            if (!$provider->isActive() || !$provider->isAvailable()) {
                continue;
            }

            foreach ($provider->getModelConfigs() as $modelConfig) {
                /** @var ModelConfig $modelConfig */
                $name = $modelConfig->getModelName();

                $models[$name] ??= [
                    'id' => $name,
                    'object' => 'model',
                    'supports_streaming' => false,
                    'providers' => [],
                ];

                $models[$name]['supports_streaming'] = $models[$name]['supports_streaming'] || $modelConfig->isSupportsStreaming();
                $models[$name]['providers'][] = [
                    'id' => $provider->getId()->toRfc4122(),
                    'name' => $provider->getName(),
                    'provider_priority' => $provider->getPriority(),
                    'model_priority' => $modelConfig->getPriority(),
                    'supports_streaming' => $modelConfig->isSupportsStreaming(),
                    'is_available' => $modelConfig->isAvailable(),
                    'unavailable_until' => $modelConfig->getUnavailableUntil()?->format(\DATE_ATOM),
                    'keys_available' => count($this->router->availableKeys($provider)),
                ];
            }
        }

        ksort($models);

        return array_values($models);
    }
}
