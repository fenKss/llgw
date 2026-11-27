<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiKey;
use App\Entity\RequestLog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Проксирование /v1/chat/completions с failover:
 *
 *   429  -> ключ помечается exhausted, берём следующий ключ провайдера;
 *   5xx  -> retry с экспоненциальным backoff, затем следующий кандидат;
 *   ключи кончились -> следующий провайдер/модель из отсортированного списка.
 */
class ChatCompletionProxy
{
    private const MAX_ATTEMPTS_PER_KEY = 2;
    private const DEFAULT_EXHAUST_SECONDS = 60;

    /** Сколько ждать первый чанк SSE, прежде чем отдать клиенту заголовки. */
    private const SNIFF_TIMEOUT_SECONDS = 10.0;

    /** Предохранитель на «заглядывание» в поток. */
    private const SNIFF_MAX_BYTES = 65536;

    /**
     * Коды/типы ошибок, которыми агрегаторы (new-api/one-api и подобные)
     * сообщают о проблеме на своей стороне или у своего апстрима. Это не
     * ошибка клиентского запроса: имеет смысл попробовать другой ключ или
     * провайдера, а не отдавать 4xx клиенту.
     */
    private const UPSTREAM_FAILURE_CODES = [
        'upstream_rejected',
        'upstream_error',
        'upstream_timeout',
        'api_connection_error',
        'server_error',
        'internal_server_error',
        'service_unavailable',
        'overloaded_error',
    ];

    private const UPSTREAM_FAILURE_TYPES = [
        'api_connection_error',
        'server_error',
        'overloaded_error',
    ];

    /** Сколько запросов подряд должно упасть по вине провайдера, чтобы модель ушла в кулдаун. */
    private const MODEL_FAILURE_THRESHOLD = 3;

    /** Длительность кулдауна модели в секундах. */
    private const MODEL_COOLDOWN_SECONDS = 300;

    /**
     * 502 означает, что сломан сам шлюз провайдера, а не конкретная модель
     * или ключ. Такого провайдера выключаем целиком на час.
     */
    private const PROVIDER_UNAVAILABLE_SECONDS = 3600;

    public function __construct(
        private RouterService $router,
        private UpstreamClient $upstream,
        private RateLimitParser $rateLimitParser,
        private HttpClientInterface $httpClient,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private RequestLogger $requestLogger,
        private ?ReasoningNormalizer $reasoning = null,
        private ?ReasoningPolicy $reasoningPolicy = null,
    ) {
        $this->reasoning ??= new ReasoningNormalizer();
        $this->reasoningPolicy ??= new ReasoningPolicy();
    }

    /**
     * @param array<string, mixed> $payload тело запроса клиента
     */
    public function handle(array $payload, ?string $model, bool $stream): Response
    {
        $modelName = ($model === null || $model === '' || $model === 'auto') ? null : $model;

        // Для стриминга провайдер обязан поддерживать streaming.
        $candidates = $this->router->findCandidates($modelName, $stream);

        if ($candidates === []) {
            $modelIsConfigured = $this->router->hasConfiguredModel($modelName, $stream);

            return $this->error(
                $modelIsConfigured
                    ? 'Все провайдеры и ключи исчерпаны или недоступны'
                    : ($stream
                        ? 'Ни один активный провайдер не поддерживает стриминг для запрошенной модели'
                        : ($modelName === null
                            ? 'Нет доступных провайдеров: проверьте активность провайдеров, модели и ключи'
                            : sprintf('Модель "%s" не найдена', $modelName))),
                $modelIsConfigured ? 'all_providers_exhausted' : 'no_provider_available',
                $modelIsConfigured ? 429 : 503,
            );
        }

        $lastError = null;
        $lastFailureStatus = null;
        $lastFailureMessage = null;
        $lastCandidate = null;

        // Модели, которые уже упали в рамках этого запроса: считаем сбой один
        // раз на модель, а не на каждую попытку/ключ.
        $failedModels = [];

        foreach ($candidates as $candidate) {
            // Провайдер мог быть выключен на предыдущей итерации этого же
            // запроса (502): остальные его модели тоже пропускаем.
            if (!$candidate->provider->isAvailable()) {
                continue;
            }

            // Если у всех ключей провайдера 429 относится именно к этой модели,
            // уводим модель в кулдаун, но не выключаем ключи целиком.
            $modelLimitedUntil = null;

            foreach ($candidate->keys as $apiKey) {
                // Провайдер может требовать свой способ отключения reasoning;
                // тогда его настройка переопределяет поля клиента.
                $requestPayload = $this->reasoningPolicy->apply($payload, $candidate->provider);
                $requestPayload['model'] = $candidate->modelName();

                for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS_PER_KEY; $attempt++) {
                    $startedAt = microtime(true);

                    try {
                        $response = $this->upstream->send($candidate->provider, $apiKey, $requestPayload, $stream);
                        $status = $response->getStatusCode();
                    } catch (TransportExceptionInterface $exception) {
                        $lastError = $exception->getMessage();
                        $this->markModelFailure($candidate, $failedModels);
                        $this->logAttempt($candidate, $apiKey, null, $startedAt, $stream, $lastError);
                        $this->logger->warning('Транспортная ошибка провайдера', [
                            'provider' => $candidate->provider->getName(),
                            'key' => $apiKey->getKeyPreview(),
                            'model' => $candidate->modelName(),
                            'error' => $lastError,
                        ]);

                        if ($attempt < self::MAX_ATTEMPTS_PER_KEY) {
                            usleep(100_000 * (2 ** ($attempt - 1)));
                            continue;
                        }

                        break;
                    }

                    $headers = $response->getHeaders(false);

                    if ($status === 429) {
                        $body = $this->readBody($response);
                        $limit = $this->rateLimitParser->parse($headers);

                        // В теле ошибки часто указано точное время сброса лимита
                        // (например, "next 7-day period starts on 27 Oct 2026 at
                        // 09:17 UTC"), тогда как Retry-After даёт лишь грубую
                        // оценку. Берём более позднее из двух.
                        $bodyResetAt = $this->rateLimitParser->parseResetHint($body);
                        $resetAt = $this->latestOf($limit->resetAt, $bodyResetAt);

                        // 429 бывает не на ключ целиком, а только на конкретную
                        // модель у аккаунта. Token Harbor: "deepseek-v4.1-flash
                        // is limited for this account ... Other models on
                        // /v1/models are unaffected". В этом случае не
                        // выключаем ключ для остальных моделей: пробуем
                        // следующий ключ, а если у всех ключей та же история —
                        // уводим саму модель в кулдаун.
                        if ($this->isModelScopedLimit($body)) {
                            $modelLimitUntil = $bodyResetAt
                                ?? $resetAt
                                ?? new \DateTimeImmutable('+' . self::DEFAULT_EXHAUST_SECONDS . ' seconds');

                            if ($modelLimitedUntil === null || $modelLimitUntil > $modelLimitedUntil) {
                                $modelLimitedUntil = $modelLimitUntil;
                            }

                            $lastError = sprintf(
                                '429 по модели %s у %s (ключ %s): лимит на модель, другие модели доступны',
                                $candidate->modelName(),
                                $candidate->provider->getName(),
                                $apiKey->getKeyPreview(),
                            );
                            $this->logAttempt($candidate, $apiKey, $status, $startedAt, $stream, null, $body);
                            $this->logger->info('Лимит по модели у провайдера, пробуем следующий ключ', [
                                'provider' => $candidate->provider->getName(),
                                'key' => $apiKey->getKeyPreview(),
                                'model' => $candidate->modelName(),
                                'until' => $modelLimitUntil->format(\DATE_ATOM),
                            ]);

                            continue 2;
                        }

                        $this->markExhausted($apiKey, new RateLimitInfo($limit->remaining, $resetAt, $limit->limit));

                        $lastError = sprintf(
                            '429 Too Many Requests от %s (ключ %s)',
                            $candidate->provider->getName(),
                            $apiKey->getKeyPreview(),
                        );
                        $this->logAttempt($candidate, $apiKey, $status, $startedAt, $stream, null, $body);
                        $this->logger->info('Ключ помечен exhausted', [
                            'provider' => $candidate->provider->getName(),
                            'key' => $apiKey->getKeyPreview(),
                            'reset_at' => $apiKey->getRateLimitReset()?->format(\DATE_ATOM),
                        ]);
                        // Переходим к следующему ключу этого же провайдера.
                        continue 2;
                    }

                    if ($status >= 500) {
                        $body = $this->readBody($response);
                        $lastError = sprintf(
                            'HTTP %d от %s (ключ %s)',
                            $status,
                            $candidate->provider->getName(),
                            $apiKey->getKeyPreview(),
                        );
                        $lastFailureStatus = $status;
                        $lastFailureMessage = $lastError;
                        $lastCandidate = $candidate;
                        $this->logAttempt($candidate, $apiKey, $status, $startedAt, $stream, null, $body);

                        // 502 — сломан шлюз провайдера: ни retry, ни другой
                        // ключ не помогут. Выключаем провайдера на час и сразу
                        // переходим к следующему кандидату.
                        if ($status === 502) {
                            $this->disableProvider($candidate);
                            break 2;
                        }

                        $this->markModelFailure($candidate, $failedModels);
                        $this->logger->warning('Ошибка провайдера, retry', [
                            'provider' => $candidate->provider->getName(),
                            'status' => $status,
                            'attempt' => $attempt,
                        ]);

                        if ($attempt < self::MAX_ATTEMPTS_PER_KEY) {
                            usleep(100_000 * (2 ** ($attempt - 1)));
                            continue;
                        }

                        break;
                    }

                    if ($status >= 400) {
                        // Тело читаем один раз: при buffer=false повторный
                        // getContent() бросает
                        // "Cannot get the content of the response twice".
                        $body = $this->readBody($response);
                        $detected = $this->detectBodyError($body ?? '');

                        // Некоторые провайдеры (агрегаторы вроде new-api/one-api)
                        // прячут за 4xx ошибку своего апстрима: upstream_rejected,
                        // upstream_error и т.п. Для клиента это не ошибка запроса,
                        // поэтому пробуем следующий ключ/провайдера.
                        if ($detected !== null && $this->isUpstreamFailure($detected)) {
                            $lastError = sprintf(
                                '%s вернул ошибку своего апстрима (HTTP %d, ключ %s): %s',
                                $candidate->provider->getName(),
                                $status,
                                $apiKey->getKeyPreview(),
                                $detected['message'],
                            );
                            // Клиенту в итоге отдаём 5xx: его запрос не виноват.
                            $lastFailureStatus = $detected['status'] >= 500 ? $detected['status'] : 502;
                            $lastFailureMessage = $detected['message'];
                            $lastCandidate = $candidate;
                            $this->markModelFailure($candidate, $failedModels);

                            $this->logAttempt($candidate, $apiKey, $status, $startedAt, $stream, null, $body);
                            $this->logger->warning('Провайдер отклонил запрос на своей стороне, failover', [
                                'provider' => $candidate->provider->getName(),
                                'key' => $apiKey->getKeyPreview(),
                                'http_status' => $status,
                                'error_code' => $detected['code'],
                                'error_type' => $detected['type'],
                            ]);

                            // Повторять тот же запрос тем же ключом бессмысленно.
                            break;
                        }

                        // Настоящая ошибка запроса (400/401/403/404): смена
                        // ключа не поможет, возвращаем ответ провайдера как есть.
                        $this->logAttempt($candidate, $apiKey, $status, $startedAt, $stream, null, $body);
                        $this->entityManager->flush();

                        return $this->passThrough($response, $candidate, $status, $stream, $body);
                    }

                    $limit = $this->rateLimitParser->parse($headers);
                    $contentType = strtolower($headers['content-type'][0] ?? '');
                    $isEventStream = $stream && str_contains($contentType, 'text/event-stream');

                    if ($isEventStream) {
                        // Смотрим первый чанк: провайдеры вроде Routeway отдают
                        // HTTP 200, а ошибку кладут первым SSE-событием.
                        try {
                            $peek = $this->peekStream($response);
                        } catch (TransportExceptionInterface $exception) {
                            $lastError = $exception->getMessage();
                            $this->markModelFailure($candidate, $failedModels);
                            $this->logAttempt($candidate, $apiKey, null, $startedAt, true, $lastError);

                            if ($attempt < self::MAX_ATTEMPTS_PER_KEY) {
                                usleep(100_000 * (2 ** ($attempt - 1)));
                                continue;
                            }

                            break;
                        }

                        $detected = $peek['error'];
                        $errorBody = $peek['prefix'];
                    } else {
                        $errorBody = $this->readBody($response);

                        if ($errorBody === null) {
                            $lastError = sprintf(
                                'Провайдер %s оборвал соединение (ключ %s)',
                                $candidate->provider->getName(),
                                $apiKey->getKeyPreview(),
                            );
                            $this->markModelFailure($candidate, $failedModels);
                            $this->logAttempt($candidate, $apiKey, null, $startedAt, $stream, $lastError);

                            if ($attempt < self::MAX_ATTEMPTS_PER_KEY) {
                                usleep(100_000 * (2 ** ($attempt - 1)));
                                continue;
                            }

                            break;
                        }

                        $detected = $this->detectBodyError($errorBody);
                    }

                    if ($detected !== null) {
                        $upstreamStatus = $detected['status'];
                        $lastError = sprintf(
                            '%s вернул ошибку при HTTP %d (ключ %s): %s',
                            $candidate->provider->getName(),
                            $status,
                            $apiKey->getKeyPreview(),
                            $detected['message'],
                        );
                        $lastFailureStatus = $upstreamStatus;
                        $lastFailureMessage = $detected['message'];
                        $lastCandidate = $candidate;
                        $this->markModelFailure($candidate, $failedModels);

                        // В логе показываем реальный статус ошибки, а не 200,
                        // чтобы она попала в фильтр «Только ошибки» с телом.
                        $this->logAttempt($candidate, $apiKey, $upstreamStatus, $startedAt, $stream, null, $errorBody);
                        $this->logger->warning('Провайдер вернул ошибку внутри успешного ответа', [
                            'provider' => $candidate->provider->getName(),
                            'key' => $apiKey->getKeyPreview(),
                            'http_status' => $status,
                            'error_status' => $upstreamStatus,
                            'stream' => $stream,
                            'attempt' => $attempt,
                        ]);

                        if ($attempt < self::MAX_ATTEMPTS_PER_KEY) {
                            usleep(100_000 * (2 ** ($attempt - 1)));
                            continue;
                        }

                        break;
                    }

                    $this->recordSuccess($candidate, $apiKey, $limit);
                    $this->logAttempt($candidate, $apiKey, $status, $startedAt, $stream);

                    if ($isEventStream) {
                        return $this->streamResponse($response, $candidate, $peek['chunks'], $peek['prefix']);
                    }

                    return new Response($this->reasoning->normalizeBody($errorBody), $status, $this->responseHeaders($response, $candidate) + [
                        'Content-Type' => $contentType !== '' ? $contentType : 'application/json',
                    ]);
                }
            }

            if ($modelLimitedUntil !== null) {
                $candidate->modelConfig->setUnavailableUntil($modelLimitedUntil);
                $this->entityManager->flush();
            }
        }

        $this->entityManager->flush();

        // Если последняя ошибка — 5xx (в том числе замаскированная под 200),
        // отдаём клиенту её, а не «все провайдеры исчерпаны».
        if ($lastFailureStatus !== null && $lastFailureStatus >= 500 && $lastCandidate !== null) {
            return new JsonResponse([
                'error' => [
                    'message' => $lastFailureMessage,
                    'type' => 'upstream_error',
                    'code' => 'provider_error',
                    'upstream_status' => $lastFailureStatus,
                    'provider' => $lastCandidate->provider->getName(),
                    'model' => $lastCandidate->modelName(),
                ],
            ], $lastFailureStatus, [
                'X-Llgw-Provider' => $this->headerValue($lastCandidate->provider->getName()),
                'X-Llgw-Model' => $this->headerValue($lastCandidate->modelName()),
            ]);
        }

        return $this->error(
            sprintf(
                'Все провайдеры и ключи исчерпаны или недоступны.%s',
                $lastError !== null ? ' Последняя ошибка: ' . $lastError : '',
            ),
            'all_providers_exhausted',
            429,
        );
    }

    /**
     * Читает начало SSE-потока, пока не станет ясно, что в нём: данные или
     * ошибка провайдера. Некоторые провайдеры (Routeway) отвечают HTTP 200,
     * а ошибку кладут первым событием: data: {"error":{...}}.
     *
     * @return array{error: ?array{status: int, message: string, code: ?string, type: ?string}, prefix: string, chunks: \Generator<int, ?string>}
     */
    private function peekStream(ResponseInterface $response): array
    {
        $chunks = $this->chunkStream($response);
        $prefix = '';
        $error = null;

        while ($chunks->valid()) {
            $content = $chunks->current();

            if ($content === null) {
                // Провайдер молчит: отдаём заголовки и keepalive, не ждём ответа.
                break;
            }

            $prefix .= $content;
            $error = $this->detectBodyError($prefix);

            if ($error !== null
                || str_contains($prefix, '"choices"')
                || strlen($prefix) >= self::SNIFF_MAX_BYTES
            ) {
                // Сдвигаем поток за уже отданный в prefix чанк, чтобы
                // streamResponse не продублировал его клиенту.
                $chunks->next();
                break;
            }

            $chunks->next();
        }

        return ['error' => $error, 'prefix' => $prefix, 'chunks' => $chunks];
    }

    /**
     * @return \Generator<int, ?string> null — чанк-таймаут (нужен keepalive)
     */
    private function chunkStream(ResponseInterface $response): \Generator
    {
        foreach ($this->httpClient->stream($response, self::SNIFF_TIMEOUT_SECONDS) as $chunk) {
            if ($chunk->isTimeout()) {
                yield null;
                continue;
            }

            if ($chunk->isLast()) {
                break;
            }

            yield $chunk->getContent();
        }
    }

    /**
     * Распознаёт ошибку в успешном (HTTP 200) ответе провайдера.
     * Проверяет и SSE data-строки, и корневой JSON.
     *
     * @return array{status: int, message: string, code: ?string, type: ?string}|null
     */
    private function detectBodyError(string $body): ?array
    {
        $candidates = [];

        // Корневой JSON (не стрим)
        $trimmed = ltrim($body);
        if (str_starts_with($trimmed, '{')) {
            $candidates[] = $body;
        }

        // SSE data-строки: data: {...}
        if (preg_match_all('/^data:\s*(\{.*\})\s*$/m', $body, $matches) > 0) {
            foreach ($matches[1] as $json) {
                $candidates[] = $json;
            }
        }

        foreach ($candidates as $json) {
            try {
                $payload = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }

            if (!is_array($payload) || !array_key_exists('error', $payload)) {
                continue;
            }

            // Нормальные чанки не содержат error (иногда там error: null).
            $error = $payload['error'];
            if ($error === null || $error === [] || $error === '') {
                continue;
            }

            // Если в объекте есть choices, это обычный чанк с полем error.
            if (isset($payload['choices'])) {
                continue;
            }

            return [
                'status' => $this->errorStatus($error),
                'message' => $this->errorMessage($error),
                'code' => is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : null,
                'type' => is_array($error) && is_string($error['type'] ?? null) ? $error['type'] : null,
            ];
        }

        return null;
    }

    /**
     * 429, который относится только к запрошенной модели у аккаунта,
     * а не ко всему ключу. Пример Token Harbor:
     *
     *   "deepseek-v4.1-flash is limited for this account for now ...
     *    Other models on /v1/models are unaffected."
     */
    private function isModelScopedLimit(?string $body): bool
    {
        if ($body === null || $body === '') {
            return false;
        }

        return preg_match(
            '/other models[^.]{0,80}unaffected|is limited for this account|model[^.]{0,40}(?:is|has been)\s+(?:temporarily\s+)?limited/i',
            $body,
        ) === 1;
    }

    /**
     * Признак того, что ошибку вернул не клиент, а сам провайдер/его апстрим.
     *
     * @param array{status: int, message: string, code: ?string, type: ?string} $error
     */
    private function isUpstreamFailure(array $error): bool
    {
        $code = strtolower((string) ($error['code'] ?? ''));
        $type = strtolower((string) ($error['type'] ?? ''));

        return in_array($code, self::UPSTREAM_FAILURE_CODES, true)
            || in_array($type, self::UPSTREAM_FAILURE_TYPES, true);
    }

    /**
     * Извлекает HTTP-статус из объекта ошибки.
     */
    private function errorStatus(mixed $error): int
    {
        if (is_array($error)) {
            foreach (['status_code', 'status', 'http_status'] as $field) {
                $value = $error[$field] ?? null;
                if (is_int($value) && $value >= 400 && $value <= 599) {
                    return $value;
                }
                if (is_string($value) && ctype_digit($value) && (int) $value >= 400 && (int) $value <= 599) {
                    return (int) $value;
                }
            }

            $code = $error['code'] ?? null;
            if (is_int($code) && $code >= 400 && $code <= 599) {
                return $code;
            }
            if (is_string($code)) {
                return match ($code) {
                    'rate_limit_error', 'rate_limit_exceeded', 'insufficient_quota' => 429,
                    'invalid_request_error', 'bad_request' => 400,
                    'authentication_error', 'invalid_api_key' => 401,
                    'permission_error', 'permission_denied' => 403,
                    'not_found_error' => 404,
                    'server_error', 'api_error', 'internal_server_error' => 500,
                    default => 502,
                };
            }
        }

        return 502;
    }

    /**
     * Форматирует сообщение ошибки.
     */
    private function errorMessage(mixed $error): string
    {
        if (is_string($error)) {
            return $this->shortenMessage($error);
        }
        if (is_array($error)) {
            $message = $error['message'] ?? null;
            $code = $error['code'] ?? null;
            if (is_string($message) && trim($message) !== '') {
                return $this->shortenMessage($message);
            }
            if (is_string($code)) {
                return $code;
            }
        }

        return 'провайдер вернул ошибку в успешном ответе';
    }

    /**
     * Обрезает сообщение об ошибке для лога/ответа.
     */
    private function shortenMessage(string $message, int $limit = 300): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $message));

        return mb_strlen($message) > $limit ? mb_substr($message, 0, $limit) . '…' : $message;
    }

    private function markExhausted(ApiKey $apiKey, RateLimitInfo $limit): void
    {
        $apiKey
            ->setIsExhausted(true)
            ->setRateLimitRemaining(0)
            ->setRateLimitReset(
                $limit->resetAt ?? new \DateTimeImmutable('+' . self::DEFAULT_EXHAUST_SECONDS . ' seconds'),
            );

        $this->entityManager->flush();
    }

    /**
     * Выключает провайдера на PROVIDER_UNAVAILABLE_SECONDS: роутер перестанет
     * отдавать ему запросы, пока не истечёт unavailable_until.
     */
    private function disableProvider(Candidate $candidate): void
    {
        $provider = $candidate->provider;
        $until = (new \DateTimeImmutable())->modify(
            sprintf('+%d seconds', self::PROVIDER_UNAVAILABLE_SECONDS),
        );

        $provider->setUnavailableUntil($until);
        $this->entityManager->flush();

        $this->logger->warning('Провайдер отключён после HTTP 502', [
            'provider' => $provider->getName(),
            'model' => $candidate->modelName(),
            'unavailable_until' => $until->format(\DATE_ATOM),
        ]);
    }

    private function recordSuccess(Candidate $candidate, ApiKey $apiKey, RateLimitInfo $limit): void
    {
        // Успешный ответ подтверждает, что провайдер снова работает:
        // подчищаем истёкший кулдаун, если он остался в БД.
        if ($candidate->provider->getUnavailableUntil() !== null) {
            $candidate->provider->setUnavailableUntil(null);
        }

        $apiKey->touch();

        if ($limit->hasRemaining()) {
            $apiKey->setRateLimitRemaining($limit->remaining);
            // remaining=0 без времени сброса: без дефолтного reset ключ выпал
            // бы из роутинга навсегда — трафик в него больше не идёт, и узнать
            // настоящее время сброса неоткуда.
            $apiKey->setRateLimitReset(
                $limit->resetAt ?? ($limit->remaining > 0
                    ? null
                    : new \DateTimeImmutable('+' . self::DEFAULT_EXHAUST_SECONDS . ' seconds')),
            );

            if ($limit->remaining > 0) {
                $apiKey->setIsExhausted(false);
            }
        }

        // Провайдер снова отвечает — снимаем кулдаун модели.
        $model = $candidate->modelConfig;
        if ($model->getConsecutiveFailures() !== 0 || $model->getUnavailableUntil() !== null) {
            $model->setConsecutiveFailures(0)->setUnavailableUntil(null);
        }

        $this->entityManager->flush();
    }

    /**
     * Считает сбой модели по вине провайдера. После MODEL_FAILURE_THRESHOLD
     * таких запросов подряд модель уходит в кулдаун и роутер её пропускает.
     *
     * Один запрос = один сбой, сколько бы ключей/попыток он ни потратил:
     * поэтому $failedModels хранит уже учтённые модели.
     *
     * @param array<string, true> $failedModels
     */
    private function markModelFailure(Candidate $candidate, array &$failedModels): void
    {
        $model = $candidate->modelConfig;
        $id = $model->getId()->toRfc4122();

        if (isset($failedModels[$id])) {
            return;
        }

        $failedModels[$id] = true;
        $now = new \DateTimeImmutable();

        // Счётчик — «ошибок подряд с последнего успеха». После кулдауна
        // достаточно одной неудачной проверки, чтобы снова его включить:
        // иначе каждая мёртвая модель стоила бы N запросов за цикл.
        $model->setConsecutiveFailures($model->getConsecutiveFailures() + 1);
        $failures = $model->getConsecutiveFailures();

        if ($failures >= self::MODEL_FAILURE_THRESHOLD) {
            $model->setUnavailableUntil($now->modify(sprintf('+%d seconds', self::MODEL_COOLDOWN_SECONDS)));

            $this->logger->warning('Модель временно выключена после серии ошибок провайдера', [
                'provider' => $candidate->provider->getName(),
                'model' => $candidate->modelName(),
                'failures' => $failures,
                'unavailable_until' => $model->getUnavailableUntil()->format(\DATE_ATOM),
            ]);
        }

        $this->entityManager->flush();
    }

    /**
     * Более позднее из двух времён сброса (null-safe).
     */
    private function latestOf(?\DateTimeImmutable $first, ?\DateTimeImmutable $second): ?\DateTimeImmutable
    {
        if ($first === null || $second === null) {
            return $first ?? $second;
        }

        return $first > $second ? $first : $second;
    }

    private function logAttempt(
        Candidate $candidate,
        ApiKey $apiKey,
        ?int $status,
        float $startedAt,
        bool $stream,
        ?string $error = null,
        ?string $body = null,
    ): void {
        $this->requestLogger->log(
            $candidate->provider,
            $apiKey,
            RequestLog::ACTION_CHAT,
            $candidate->modelName(),
            $status,
            $startedAt,
            $stream,
            $error,
            $body,
        );
    }

    /**
     * Тело ответа нужно только для лога ошибки: если провайдер оборвал
     * соединение на чтении, лог всё равно должен записаться.
     */
    private function readBody(ResponseInterface $response): ?string
    {
        try {
            return $response->getContent(false);
        } catch (TransportExceptionInterface) {
            return null;
        }
    }

    /**
     * @param string|null $body уже прочитанное тело (для buffer=false читать повторно нельзя)
     */
    private function passThrough(
        ResponseInterface $response,
        Candidate $candidate,
        int $status,
        bool $stream,
        ?string $body = null,
    ): Response {
        $contentType = $response->getHeaders(false)['content-type'][0] ?? 'application/json';

        $body ??= $this->readBody($response) ?? '';

        return new Response($body, $status, $this->responseHeaders($response, $candidate) + [
            'Content-Type' => $contentType,
            'X-Accel-Buffering' => $stream ? 'no' : 'yes',
        ]);
    }

    /**
     * @param \Generator<int, ?string> $chunks уже начатый поток (первый чанк лежит в $prefix)
     */
    private function streamResponse(
        ResponseInterface $response,
        Candidate $candidate,
        \Generator $chunks,
        string $prefix,
    ): Response {
        $contentType = $response->getHeaders(false)['content-type'][0] ?? 'text/event-stream';

        $streamed = new StreamedResponse(function () use ($response, $candidate, $chunks, $prefix): void {
            $this->reasoning->resetStream();

            $emit = function (string $bytes): void {
                if ($bytes !== '') {
                    echo $bytes;
                    flush();
                }
            };

            // Первый чанк уже вычитан при «заглядывании» — отдаём его как есть,
            // иначе клиент теряет начало ответа.
            $emit($this->reasoning->feedStream($prefix));

            try {
                while ($chunks->valid()) {
                    $content = $chunks->current();

                    if ($content === null) {
                        // SSE-комментарий-keepalive, чтобы прокси не рвал соединение
                        echo ": keep-alive\n\n";
                        flush();
                        $chunks->next();
                        continue;
                    }

                    $emit($this->reasoning->feedStream($content));
                    $chunks->next();
                }
            } catch (TransportExceptionInterface $exception) {
                // Заголовки уже отправлены: поменять статус нельзя, поэтому
                // завершаем поток корректным SSE-событием с ошибкой.
                $this->logger->warning('Обрыв SSE-потока провайдера', [
                    'provider' => $candidate->provider->getName(),
                    'model' => $candidate->modelName(),
                    'error' => $exception->getMessage(),
                ]);

                $emit($this->reasoning->flushStream());

                echo 'data: ' . json_encode([
                    'error' => [
                        'message' => 'Поток провайдера прерван: ' . $exception->getMessage(),
                        'type' => 'upstream_error',
                        'code' => 'stream_interrupted',
                    ],
                ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n\n";
                flush();

                return;
            }

            // Отдаём «хвост», если поток оборвался без [DONE].
            $emit($this->reasoning->flushStream());
        }, $response->getStatusCode(), $this->responseHeaders($response, $candidate) + [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);

        $streamed->headers->remove('Expires');

        return $streamed;
    }

    /**
     * Заголовки ответа клиенту:
     *   - все X-* от провайдера (rate limit, request id и т.п.) пробрасываются как есть;
     *   - собственные X-Llgw-* с моделью и провайдером, обслужившими запрос.
     *
     * Служебные X-Accel-* и X-Llgw-* из ответа провайдера отбрасываются:
     * первые управляют буферизацией nginx, вторые не должны подделываться.
     *
     * @return array<string, string>
     */
    private function responseHeaders(ResponseInterface $response, Candidate $candidate): array
    {
        $headers = [
            'X-Llgw-Provider' => $this->headerValue($candidate->provider->getName()),
            'X-Llgw-Model' => $this->headerValue($candidate->modelName()),
        ];

        foreach ($response->getHeaders(false) as $name => $values) {
            $lower = strtolower($name);

            if (!str_starts_with($lower, 'x-')
                || str_starts_with($lower, 'x-llgw-')
                || str_starts_with($lower, 'x-accel-')
                || $lower === 'x-powered-by'
            ) {
                continue;
            }

            $headers[$name] = implode(', ', array_map(
                fn (string $value): string => $this->headerValue($value),
                $values,
            ));
        }

        return $headers;
    }

    /**
     * Значение HTTP-заголовка должно быть ASCII: кириллические имена
     * провайдеров/моделей кодируем, чтобы клиент не спотыкался на бинарных байтах.
     */
    private function headerValue(string $value): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $value) === 1 ? $value : rawurlencode($value);
    }

    private function error(string $message, string $code, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'message' => $message,
                'type' => 'llgw_error',
                'code' => $code,
            ],
        ], $status);
    }
}
