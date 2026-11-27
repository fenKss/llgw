<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiKey;
use App\Entity\ModelConfig;
use App\Entity\Provider;
use App\Entity\RequestLog;

/**
 * Единое представление сущностей в Admin API.
 */
class ApiPresenter
{
    public function provider(Provider $provider, bool $detailed = true): array
    {
        $keys = $provider->getApiKeys()->toArray();
        $availableKeys = array_filter($keys, static fn (ApiKey $key): bool => $key->isAvailable());

        $data = [
            'id' => $provider->getId()->toRfc4122(),
            'name' => $provider->getName(),
            'base_url' => $provider->getBaseUrl(),
            'priority' => $provider->getPriority(),
            'is_active' => $provider->isActive(),
            'is_available' => $provider->isAvailable(),
            'unavailable_until' => $provider->getUnavailableUntil()?->format(\DATE_ATOM),
            'reasoning_mode' => $provider->getReasoningMode(),
            'reasoning_params' => $provider->getReasoningParams(),
            'created_at' => $provider->getCreatedAt()->format(\DATE_ATOM),
            'keys_count' => count($keys),
            'available_keys' => count($availableKeys),
            'models_count' => $provider->getModelConfigs()->count(),
        ];

        if ($detailed) {
            $data['keys'] = array_map(fn (ApiKey $key): array => $this->apiKey($key), $keys);
            $data['models'] = array_map(fn (ModelConfig $model): array => $this->model($model), $provider->getModelConfigs()->toArray());

            $priorities = array_map(static fn (ModelConfig $model): int => $model->getPriority(), $provider->getModelConfigs()->toArray());
            $data['model_priority_min'] = $priorities === [] ? null : min($priorities);
        }

        return $data;
    }

    public function apiKey(ApiKey $apiKey): array
    {
        return [
            'id' => $apiKey->getId()->toRfc4122(),
            'provider_id' => $apiKey->getProvider()?->getId()->toRfc4122(),
            'provider_name' => $apiKey->getProvider()?->getName(),
            'key_preview' => $apiKey->getKeyPreview(),
            'key_hash' => substr($apiKey->getKeyHash(), 0, 12) . '...',
            'last_used_at' => $apiKey->getLastUsedAt()?->format(\DATE_ATOM),
            'rate_limit_remaining' => $apiKey->getRateLimitRemaining(),
            'rate_limit_reset' => $apiKey->getRateLimitReset()?->format(\DATE_ATOM),
            'is_exhausted' => $apiKey->isExhausted(),
            'is_available' => $apiKey->isAvailable(),
            'status' => $this->keyStatus($apiKey),
            'created_at' => $apiKey->getCreatedAt()->format(\DATE_ATOM),
        ];
    }

    public function model(ModelConfig $model): array
    {
        return [
            'id' => $model->getId()->toRfc4122(),
            'provider_id' => $model->getProvider()?->getId()->toRfc4122(),
            'model_name' => $model->getModelName(),
            'priority' => $model->getPriority(),
            'supports_streaming' => $model->isSupportsStreaming(),
            'is_available' => $model->isAvailable(),
            'consecutive_failures' => $model->getConsecutiveFailures(),
            'unavailable_until' => $model->getUnavailableUntil()?->format(\DATE_ATOM),
        ];
    }

    public function requestLog(RequestLog $log): array
    {
        return [
            'id' => $log->getId()->toRfc4122(),
            'provider_id' => $log->getProvider()?->getId()->toRfc4122(),
            'provider_name' => $log->getProvider()?->getName(),
            'key_preview' => $log->getKeyPreview(),
            'action' => $log->getAction(),
            'model' => $log->getModelName(),
            'status_code' => $log->getStatusCode(),
            'duration_ms' => $log->getDurationMs(),
            'is_stream' => $log->isStream(),
            'is_error' => $log->isFailure(),
            'error' => $log->getError(),
            'response_body' => $log->getResponseBody(),
            'created_at' => $log->getCreatedAt()->format(\DATE_ATOM),
        ];
    }

    /**
     * green  — ключ доступен и лимит не критичен (или ещё неизвестен);
     * yellow — лимит почти исчерпан;
     * red    — ключ помечен exhausted / остаток 0 и окно сброса ещё не прошло.
     *
     * Важно: истёкший rate_limit_reset делает ключ снова доступным, поэтому
     * статус считается от isAvailable(), а не от одного флага is_exhausted.
     */
    public function keyStatus(ApiKey $apiKey): string
    {
        if (!$apiKey->isAvailable()) {
            return 'red';
        }

        $remaining = $apiKey->getRateLimitRemaining();
        if ($remaining > 0 && $remaining <= 5) {
            return 'yellow';
        }

        return 'green';
    }
}
