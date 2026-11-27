<?php

declare(strict_types=1);

namespace App\Controller\V1;

use App\Entity\ModelConfig;
use App\Repository\ProviderRepository;
use App\Service\RouterService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Агрегированный список моделей от всех активных провайдеров,
 * у которых есть хотя бы один доступный ключ.
 */
class ModelsController
{
    public function __construct(
        private ProviderRepository $providerRepository,
        private RouterService $router,
    ) {
    }

    #[Route('/v1/models', name: 'v1_models', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        /** @var array<string, array<string, mixed>> $models */
        $models = [];

        foreach ($this->providerRepository->findActiveWithDetails() as $provider) {
            // Провайдер в кулдауне после 502 сейчас не обслуживает запросы —
            // не показываем его модели как доступные.
            if (!$provider->isAvailable() || !$this->router->hasAvailableKey($provider)) {
                continue;
            }

            foreach ($provider->getModelConfigs() as $modelConfig) {
                /** @var ModelConfig $modelConfig */
                $name = $modelConfig->getModelName();

                $models[$name] ??= [
                    'id' => $name,
                    'object' => 'model',
                    'created' => $provider->getCreatedAt()->getTimestamp(),
                    'owned_by' => 'llgw',
                    'providers' => [],
                ];

                $models[$name]['providers'][] = [
                    'id' => $provider->getId()->toRfc4122(),
                    'name' => $provider->getName(),
                    'provider_priority' => $provider->getPriority(),
                    'model_priority' => $modelConfig->getPriority(),
                    'supports_streaming' => $modelConfig->isSupportsStreaming(),
                    'keys_available' => count($this->router->availableKeys($provider)),
                ];
            }
        }

        foreach ($models as &$model) {
            usort($model['providers'], static function (array $a, array $b): int {
                return [$a['provider_priority'], $a['model_priority']] <=> [$b['provider_priority'], $b['model_priority']];
            });
            $model['supports_streaming'] = in_array(true, array_column($model['providers'], 'supports_streaming'), true);
        }
        unset($model);

        return new JsonResponse([
            'object' => 'list',
            'data' => array_values($models),
        ]);
    }
}
