<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ApiKey;
use App\Entity\ModelConfig;
use App\Entity\Provider;
use App\Entity\RequestLog;
use App\Exception\ValidationException;
use App\Repository\ApiKeyRepository;
use App\Repository\ProviderRepository;
use App\Repository\RequestLogRepository;
use App\Service\ApiPresenter;
use App\Service\KeyCipher;
use App\Service\ReasoningPolicy;
use App\Service\RouterService;
use App\Service\UpstreamClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

#[Route('/admin')]
class ProviderController
{
    public function __construct(
        private ProviderRepository $providerRepository,
        private ApiKeyRepository $apiKeyRepository,
        private EntityManagerInterface $entityManager,
        private ValidatorInterface $validator,
        private ApiPresenter $presenter,
        private KeyCipher $keyCipher,
        private RouterService $router,
        private UpstreamClient $upstream,
        private RequestLogRepository $requestLogRepository,
        private int $requestLogRetentionDays,
    ) {
    }

    #[Route('/providers', name: 'admin_providers_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $providers = $this->providerRepository->findAllWithDetails();
        $this->releaseExpiredLimits($providers);

        $items = array_map(
            fn (Provider $provider): array => $this->presenter->provider($provider),
            $providers,
        );

        return new JsonResponse(['data' => $items, 'total' => count($items)]);
    }

    #[Route('/providers', name: 'admin_providers_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $payload = $this->jsonBody($request);

        $provider = new Provider();
        $this->applyProviderFields($provider, $payload);
        $this->validate($provider);

        $this->entityManager->persist($provider);
        $this->entityManager->flush();

        return new JsonResponse($this->presenter->provider($provider), Response::HTTP_CREATED);
    }

    #[Route('/providers/{id}', name: 'admin_providers_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        $provider = $this->findProvider($id);
        $this->releaseExpiredLimits([$provider]);

        return new JsonResponse($this->presenter->provider($provider));
    }

    #[Route('/providers/{id}', name: 'admin_providers_update', methods: ['PUT', 'PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $provider = $this->findProvider($id);
        $this->applyProviderFields($provider, $this->jsonBody($request));
        $this->validate($provider);

        $this->entityManager->flush();

        return new JsonResponse($this->presenter->provider($provider));
    }

    #[Route('/providers/{id}', name: 'admin_providers_delete', methods: ['DELETE'])]
    public function delete(string $id): Response
    {
        $provider = $this->findProvider($id);
        $this->entityManager->remove($provider);
        $this->entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    // -------------------------------------------------------- upstream models

    /**
     * Запрашивает список моделей у самого провайдера (GET <base>/models),
     * чтобы их можно было выбрать в UI и добавить в пул.
     */
    #[Route('/providers/{id}/upstream-models', name: 'admin_providers_upstream_models', methods: ['GET'])]
    public function listUpstreamModels(string $id): JsonResponse
    {
        $provider = $this->findProvider($id);

        $keys = array_values($provider->getApiKeys()->toArray());
        if ($keys === []) {
            throw new BadRequestHttpException(
                'Сначала добавьте API-ключ провайдера: без него нельзя запросить список моделей',
            );
        }

        // Для служебного запроса берём доступный ключ, а если все exhausted —
        // первый попавшийся: список моделей обычно доступен и с исчерпанным лимитом.
        $availableKeys = $this->router->availableKeys($provider);
        $apiKey = $availableKeys[0] ?? $keys[0];

        try {
            $models = $this->upstream->fetchModels($provider, $apiKey);
        } catch (TransportExceptionInterface $exception) {
            return $this->upstreamError(sprintf(
                'Не удалось подключиться к провайдеру: %s',
                $exception->getMessage(),
            ));
        } catch (\RuntimeException $exception) {
            return $this->upstreamError($exception->getMessage());
        }

        return new JsonResponse([
            'data' => $models,
            'total' => count($models),
            'provider' => [
                'id' => (string) $provider->getId(),
                'name' => $provider->getName(),
            ],
        ]);
    }

    // ---------------------------------------------------------------- models

    #[Route('/providers/{id}/models', name: 'admin_models_list', methods: ['GET'])]
    public function listModels(string $id): JsonResponse
    {
        $provider = $this->findProvider($id);
        $models = array_map(
            fn (ModelConfig $model): array => $this->presenter->model($model),
            $provider->getModelConfigs()->toArray(),
        );

        return new JsonResponse(['data' => $models, 'total' => count($models)]);
    }

    #[Route('/providers/{id}/models', name: 'admin_models_create', methods: ['POST'])]
    public function createModel(string $id, Request $request): JsonResponse
    {
        $provider = $this->findProvider($id);
        $payload = $this->jsonBody($request);

        $modelName = trim((string) ($payload['model_name'] ?? ''));
        if ($modelName === '') {
            throw new BadRequestHttpException('Поле "model_name" обязательно');
        }

        $existing = $this->entityManager->getRepository(ModelConfig::class)
            ->findOneBy(['provider' => $provider, 'modelName' => $modelName]);
        if ($existing !== null) {
            throw new ConflictHttpException(sprintf('Модель "%s" уже добавлена провайдеру', $modelName));
        }

        $model = (new ModelConfig())
            ->setProvider($provider)
            ->setModelName($modelName);

        if (isset($payload['priority'])) {
            $model->setPriority((int) $payload['priority']);
        }
        if (isset($payload['supports_streaming'])) {
            $model->setSupportsStreaming((bool) $payload['supports_streaming']);
        }

        $this->validate($model);

        $provider->addModelConfig($model);
        $this->entityManager->persist($model);
        $this->entityManager->flush();

        return new JsonResponse($this->presenter->model($model), Response::HTTP_CREATED);
    }

    #[Route('/providers/{id}/models/{modelId}', name: 'admin_models_update', methods: ['PUT', 'PATCH'])]
    public function updateModel(string $id, string $modelId, Request $request): JsonResponse
    {
        $provider = $this->findProvider($id);
        $model = $this->findModel($provider, $modelId);
        $payload = $this->jsonBody($request);

        if (array_key_exists('model_name', $payload)) {
            $newName = trim((string) $payload['model_name']);
            if ($newName !== $model->getModelName()) {
                $duplicate = $this->entityManager->getRepository(ModelConfig::class)
                    ->findOneBy(['provider' => $provider, 'modelName' => $newName]);
                if ($duplicate !== null) {
                    throw new ConflictHttpException(sprintf('Модель "%s" уже добавлена провайдеру', $newName));
                }
                $model->setModelName($newName);
            }
        }
        if (array_key_exists('priority', $payload)) {
            $model->setPriority((int) $payload['priority']);
        }
        if (array_key_exists('supports_streaming', $payload)) {
            $model->setSupportsStreaming((bool) $payload['supports_streaming']);
        }

        $this->validate($model);
        $this->entityManager->flush();

        return new JsonResponse($this->presenter->model($model));
    }

    #[Route('/providers/{id}/models/{modelId}', name: 'admin_models_delete', methods: ['DELETE'])]
    public function deleteModel(string $id, string $modelId): Response
    {
        $provider = $this->findProvider($id);
        $model = $this->findModel($provider, $modelId);

        $provider->removeModelConfig($model);
        $this->entityManager->remove($model);
        $this->entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    // ------------------------------------------------------------------ keys

    #[Route('/providers/{id}/keys', name: 'admin_keys_list', methods: ['GET'])]
    public function listKeys(string $id): JsonResponse
    {
        $provider = $this->findProvider($id);
        $keys = array_map(
            fn (ApiKey $key): array => $this->presenter->apiKey($key),
            $provider->getApiKeys()->toArray(),
        );

        return new JsonResponse(['data' => $keys, 'total' => count($keys)]);
    }

    #[Route('/providers/{id}/keys', name: 'admin_keys_create', methods: ['POST'])]
    public function createKey(string $id, Request $request): JsonResponse
    {
        $provider = $this->findProvider($id);
        $payload = $this->jsonBody($request);

        $plainKey = trim((string) ($payload['key'] ?? ''));
        if ($plainKey === '') {
            throw new BadRequestHttpException('Поле "key" обязательно: передайте API-ключ провайдера');
        }

        $hash = $this->keyCipher->hash($plainKey);
        if ($this->apiKeyRepository->findOneBy(['provider' => $provider, 'keyHash' => $hash]) !== null) {
            throw new ConflictHttpException('Такой ключ уже добавлен этому провайдеру');
        }

        $apiKey = (new ApiKey())->setProvider($provider);
        $this->keyCipher->apply($apiKey, $plainKey);

        if (isset($payload['rate_limit_remaining'])) {
            $apiKey->setRateLimitRemaining((int) $payload['rate_limit_remaining']);
        }

        $provider->addApiKey($apiKey);
        $this->entityManager->persist($apiKey);
        $this->entityManager->flush();

        return new JsonResponse($this->presenter->apiKey($apiKey), Response::HTTP_CREATED);
    }

    #[Route('/providers/{id}/keys/{keyId}', name: 'admin_keys_delete', methods: ['DELETE'])]
    public function deleteKey(string $id, string $keyId): Response
    {
        $provider = $this->findProvider($id);
        $apiKey = $this->findKey($provider, $keyId);

        $provider->removeApiKey($apiKey);
        $this->entityManager->remove($apiKey);
        $this->entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/providers/{id}/keys/{keyId}/exhaust', name: 'admin_keys_exhaust', methods: ['POST'])]
    public function exhaustKey(string $id, string $keyId, Request $request): JsonResponse
    {
        $provider = $this->findProvider($id);
        $apiKey = $this->findKey($provider, $keyId);
        $payload = $this->jsonBody($request, allowEmpty: true);

        $seconds = max(1, (int) ($payload['seconds'] ?? 60));

        $apiKey
            ->setIsExhausted(true)
            ->setRateLimitRemaining(0)
            ->setRateLimitReset(new \DateTimeImmutable(sprintf('+%d seconds', $seconds)));

        $this->entityManager->flush();

        return new JsonResponse($this->presenter->apiKey($apiKey));
    }

    /**
     * Досрочно вернуть провайдера в пул после автоматического отключения
     * (например, если он ответил 502, а проблему уже починили).
     */
    #[Route('/providers/{id}/availability', name: 'admin_providers_availability_reset', methods: ['POST'])]
    public function resetAvailability(string $id): JsonResponse
    {
        $provider = $this->findProvider($id);
        $provider->setUnavailableUntil(null);

        $this->entityManager->flush();

        return new JsonResponse($this->presenter->provider($provider));
    }

    #[Route('/providers/{id}/keys/{keyId}/reset', name: 'admin_keys_reset', methods: ['POST'])]
    public function resetKey(string $id, string $keyId): JsonResponse
    {
        $provider = $this->findProvider($id);
        $apiKey = $this->findKey($provider, $keyId);

        $apiKey
            ->setIsExhausted(false)
            ->setRateLimitRemaining(ApiKey::REMAINING_UNKNOWN)
            ->setRateLimitReset(null);

        $this->entityManager->flush();

        return new JsonResponse($this->presenter->apiKey($apiKey));
    }

    // ------------------------------------------------------------------ logs

    /**
     * Лог обращений к провайдеру: что дёргали (chat/completions, models),
     * какая модель, статус и (для ошибок) тело ответа.
     */
    #[Route('/providers/{id}/logs', name: 'admin_provider_logs', methods: ['GET'])]
    public function listLogs(string $id, Request $request): JsonResponse
    {
        $provider = $this->findProvider($id);

        $limit = max(1, min(200, (int) $request->query->get('limit', 50)));
        $onlyErrors = $request->query->getBoolean('only_errors');

        // Заодно чистим старое: TTL действует только для этого провайдера,
        // потому что лог открывают в его карточке.
        $this->requestLogRepository->pruneOlderThan(
            new \DateTimeImmutable(sprintf('-%d days', max(1, $this->requestLogRetentionDays))),
            $provider,
        );

        $logs = $this->requestLogRepository->findByProvider($provider, $limit, $onlyErrors);

        return new JsonResponse([
            'data' => array_map(fn (RequestLog $log): array => $this->presenter->requestLog($log), $logs),
            'total' => $this->requestLogRepository->countByProvider($provider, $onlyErrors),
            'retention_days' => max(1, $this->requestLogRetentionDays),
        ]);
    }

    #[Route('/providers/{id}/logs', name: 'admin_provider_logs_clear', methods: ['DELETE'])]
    public function clearLogs(string $id): Response
    {
        $provider = $this->findProvider($id);
        $this->requestLogRepository->deleteByProvider($provider);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    // --------------------------------------------------------------- helpers

    /**
     * Снимает устаревшие флаги exhausted: если окно rate_limit_reset прошло,
     * ключ снова доступен, и UI не должен показывать «лимит».
     *
     * @param Provider[] $providers
     */
    private function releaseExpiredLimits(array $providers): void
    {
        $changed = false;

        foreach ($providers as $provider) {
            // Истёкший кулдаун провайдера (после 502) тоже чистим, чтобы UI
            // не показывал «недоступен» и в БД не копились старые значения.
            if ($provider->getUnavailableUntil() !== null && $provider->isAvailable()) {
                $provider->setUnavailableUntil(null);
                $changed = true;
            }

            foreach ($provider->getApiKeys() as $apiKey) {
                $changed = $apiKey->releaseExpiredLimit() || $changed;
            }
        }

        if ($changed) {
            $this->entityManager->flush();
        }
    }

    private function upstreamError(string $message): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'message' => $message,
                'type' => 'upstream_error',
                'code' => 'upstream_models_error',
            ],
        ], Response::HTTP_BAD_GATEWAY);
    }

    /** @param array<string, mixed> $payload */
    private function applyProviderFields(Provider $provider, array $payload): void
    {
        if (array_key_exists('name', $payload)) {
            $provider->setName((string) $payload['name']);
        }
        if (array_key_exists('base_url', $payload)) {
            $provider->setBaseUrl((string) $payload['base_url']);
        }
        if (array_key_exists('priority', $payload)) {
            $provider->setPriority((int) $payload['priority']);
        }
        if (array_key_exists('is_active', $payload)) {
            $provider->setIsActive((bool) $payload['is_active']);
        }
        if (array_key_exists('reasoning_mode', $payload)) {
            $mode = $payload['reasoning_mode'];
            $provider->setReasoningMode($mode === null ? null : (string) $mode);
        }
        if (array_key_exists('reasoning_params', $payload)) {
            $provider->setReasoningParams($this->reasoningParams($payload['reasoning_params']));
        }

        if ($provider->getReasoningMode() === ReasoningPolicy::MODE_CUSTOM
            && ($provider->getReasoningParams() ?? []) === []
        ) {
            throw new BadRequestHttpException(
                'Для режима "custom" заполните "reasoning_params": JSON-объект с параметрами запроса',
            );
        }
    }

    /**
     * Произвольные параметры запроса для режима custom.
     *
     * @return array<string, mixed>|null
     */
    private function reasoningParams(mixed $params): ?array
    {
        if ($params === null) {
            return null;
        }

        if (!is_array($params) || ($params !== [] && array_is_list($params))) {
            throw new BadRequestHttpException('Поле "reasoning_params" должно быть JSON-объектом');
        }

        foreach (ReasoningPolicy::RESERVED_KEYS as $field) {
            if (array_key_exists($field, $params)) {
                throw new BadRequestHttpException(sprintf(
                    'Поле "reasoning_params.%s" переопределять нельзя',
                    $field,
                ));
            }
        }

        return $params;
    }

    private function findProvider(string $id): Provider
    {
        $uuid = $this->parseUuid($id);
        $provider = $uuid === null ? null : $this->providerRepository->find($uuid);

        if ($provider === null) {
            throw new NotFoundHttpException('Провайдер не найден');
        }

        return $provider;
    }

    private function findModel(Provider $provider, string $modelId): ModelConfig
    {
        $uuid = $this->parseUuid($modelId);
        foreach ($provider->getModelConfigs() as $model) {
            if ($uuid !== null && $model->getId()->equals($uuid)) {
                return $model;
            }
        }

        throw new NotFoundHttpException('Модель не найдена у провайдера');
    }

    private function findKey(Provider $provider, string $keyId): ApiKey
    {
        $uuid = $this->parseUuid($keyId);
        foreach ($provider->getApiKeys() as $key) {
            if ($uuid !== null && $key->getId()->equals($uuid)) {
                return $key;
            }
        }

        throw new NotFoundHttpException('Ключ не найден у провайдера');
    }

    private function parseUuid(string $value): ?Uuid
    {
        try {
            return Uuid::fromString($value);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function jsonBody(Request $request, bool $allowEmpty = false): array
    {
        $content = trim($request->getContent());
        if ($content === '') {
            if ($allowEmpty) {
                return [];
            }
            throw new BadRequestHttpException('Тело запроса не может быть пустым');
        }

        try {
            $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('Некорректный JSON в теле запроса');
        }

        if (!is_array($data)) {
            throw new BadRequestHttpException('Тело запроса должно быть JSON-объектом');
        }

        return $data;
    }

    private function validate(object $entity): void
    {
        $violations = $this->validator->validate($entity);
        if ($violations->count() === 0) {
            return;
        }

        $errors = [];
        foreach ($violations as $violation) {
            $errors[(string) $violation->getPropertyPath()] = (string) $violation->getMessage();
        }

        throw new ValidationException($errors);
    }
}
