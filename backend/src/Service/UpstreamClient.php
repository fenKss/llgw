<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiKey;
use App\Entity\Provider;
use App\Entity\RequestLog;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Отправка запросов к OpenAI-совместимым провайдерам.
 */
class UpstreamClient
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private KeyCipher $keyCipher,
        private int $upstreamTimeout,
        private RequestLogger $requestLogger,
    ) {
    }

    /**
     * Поддерживаем три формата base_url, которые встречаются у провайдеров:
     *
     *   1) корень API:                 https://api.openai.com
     *      -> https://api.openai.com/v1/chat/completions
     *   2) база с версией/prefixed API: https://api.z.ai/api/paas/v4
     *                                   https://openrouter.ai/api/v1
     *                                   https://generativelanguage.googleapis.com/v1beta/openai
     *      -> .../chat/completions
     *   3) готовый endpoint:            https://api.z.ai/api/paas/v4/chat/completions
     *      -> используется как есть
     */
    public function endpoint(Provider $provider, string $path): string
    {
        $base = rtrim(trim($provider->getBaseUrl()), '/');

        // Готовый endpoint: .../chat/completions. Для /models заменяем хвост,
        // чтобы получить .../models, а не .../chat/completions/v1/models.
        if (str_ends_with($base, '/chat/completions')) {
            return substr($base, 0, -strlen('/chat/completions')) . $path;
        }

        if (preg_match('~(/v\d+(?:[a-z]+\d*)?|/openai)$~i', $base) === 1) {
            return $base . $path;
        }

        return $base . '/v1' . $path;
    }

    /**
     * Список моделей провайдера (OpenAI-совместимый GET /models).
     *
     * @return list<array{id: string, owned_by: ?string}>
     */
    public function fetchModels(Provider $provider, ApiKey $apiKey): array
    {
        $startedAt = microtime(true);

        $response = $this->httpClient->request('GET', $this->endpoint($provider, '/models'), [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->keyCipher->decryptKey($apiKey),
                'Accept' => 'application/json',
            ],
            'timeout' => $this->upstreamTimeout,
        ]);

        try {
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface $exception) {
            $this->requestLogger->log(
                $provider,
                $apiKey,
                RequestLog::ACTION_MODELS,
                null,
                null,
                $startedAt,
                false,
                $exception->getMessage(),
            );

            throw $exception;
        }

        // Тело сохранится только если статус не 2xx — это решает RequestLogger.
        $this->requestLogger->log(
            $provider,
            $apiKey,
            RequestLog::ACTION_MODELS,
            null,
            $status,
            $startedAt,
            false,
            null,
            $body,
        );

        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException(sprintf(
                'Провайдер вернул HTTP %d при запросе списка моделей: %s',
                $status,
                $this->shorten($body),
            ));
        }

        try {
            $payload = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('Провайдер вернул некорректный JSON вместо списка моделей');
        }

        $items = $this->extractModelItems($payload);
        if ($items === null) {
            throw new \RuntimeException('Ответ провайдера не содержит списка моделей');
        }

        $models = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $id = $item;
                $ownedBy = null;
            } elseif (is_array($item)) {
                $id = $item['id'] ?? $item['name'] ?? $item['model'] ?? null;
                $ownedBy = isset($item['owned_by']) && is_string($item['owned_by']) ? $item['owned_by'] : null;
            } else {
                continue;
            }

            $id = is_string($id) ? trim($id) : '';
            if ($id === '') {
                continue;
            }

            // Дедупликация: некоторые провайдеры отдают один и тот же id несколько раз.
            if (isset($models[$id])) {
                if ($models[$id]['owned_by'] === null && $ownedBy !== null) {
                    $models[$id]['owned_by'] = $ownedBy;
                }
                continue;
            }

            $models[$id] = ['id' => $id, 'owned_by' => $ownedBy];
        }

        return array_values($models);
    }

    /** @return list<mixed>|null */
    private function extractModelItems(mixed $payload): ?array
    {
        if (!is_array($payload)) {
            return null;
        }

        if (array_is_list($payload)) {
            return $payload;
        }

        foreach (['data', 'models'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return array_values($payload[$key]);
            }
        }

        return null;
    }

    private function shorten(string $value, int $limit = 300): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit) . '…' : $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function send(Provider $provider, ApiKey $apiKey, array $payload, bool $stream): ResponseInterface
    {
        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->keyCipher->decryptKey($apiKey),
                'Content-Type' => 'application/json',
                'Accept' => $stream ? 'text/event-stream' : 'application/json',
            ],
            'json' => $payload,
            // Для SSE отключаем буферизацию, чтобы чанки шли сразу клиенту.
            'buffer' => !$stream,
            // timeout в Symfony HttpClient — это idle timeout: 0 трактуется как
            // «сразу истёк», поэтому всегда задаём явное значение.
            'timeout' => $this->upstreamTimeout,
            'max_duration' => 0,
        ];

        return $this->httpClient->request('POST', $this->endpoint($provider, '/chat/completions'), $options);
    }
}
