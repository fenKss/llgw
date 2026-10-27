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

    public function __construct(
        private RouterService $router,
        private UpstreamClient $upstream,
        private RateLimitParser $rateLimitParser,
        private HttpClientInterface $httpClient,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private RequestLogger $requestLogger,
    ) {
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

        foreach ($candidates as $candidate) {
            foreach ($candidate->keys as $apiKey) {
                $requestPayload = $payload;
                $requestPayload['model'] = $candidate->modelName();

                for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS_PER_KEY; $attempt++) {
                    $startedAt = microtime(true);

                    try {
                        $response = $this->upstream->send($candidate->provider, $apiKey, $requestPayload, $stream);
                        $status = $response->getStatusCode();
                    } catch (TransportExceptionInterface $exception) {
                        $lastError = $exception->getMessage();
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
                        $resetAt = $this->latestOf(
                            $limit->resetAt,
                            $this->rateLimitParser->parseResetHint($body),
                        );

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
                        // Ошибка запроса (400/401/403/404): смена ключа не поможет,
                        // возвращаем ответ провайдера как есть.
                        $this->logAttempt($candidate, $apiKey, $status, $startedAt, $stream, null, $this->readBody($response));
                        $this->entityManager->flush();

                        return $this->passThrough($response, $candidate, $status, $stream);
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

                    $this->recordSuccess($apiKey, $limit);
                    $this->logAttempt($candidate, $apiKey, $status, $startedAt, $stream);

                    if ($isEventStream) {
                        return $this->streamResponse($response, $candidate, $peek['chunks'], $peek['prefix']);
                    }

                    return new Response($errorBody, $status, $this->responseHeaders($response, $candidate) + [
                        'Content-Type' => $contentType !== '' ? $contentType : 'application/json',
                    ]);
                }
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

    private function recordSuccess(ApiKey $apiKey, RateLimitInfo $limit): void
    {
        $apiKey->touch();

        if ($limit->hasRemaining()) {
            $apiKey->setRateLimitRemaining($limit->remaining);
            $apiKey->setRateLimitReset($limit->resetAt);

            if ($limit->remaining > 0) {
                $apiKey->setIsExhausted(false);
            }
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

    private function passThrough(ResponseInterface $response, Candidate $candidate, int $status, bool $stream): Response
    {
        $contentType = $response->getHeaders(false)['content-type'][0] ?? 'application/json';

        return new Response($response->getContent(false), $status, $this->responseHeaders($response, $candidate) + [
            'Content-Type' => $contentType,
            'X-Accel-Buffering' => $stream ? 'no' : 'yes',
        ]);
    }

    private function streamResponse(ResponseInterface $response, Candidate $candidate): Response
    {
        $contentType = $response->getHeaders(false)['content-type'][0] ?? 'text/event-stream';

        $streamed = new StreamedResponse(function () use ($response): void {
            foreach ($this->httpClient->stream($response) as $chunk) {
                if ($chunk->isTimeout()) {
                    // SSE-комментарий-keepalive, чтобы прокси не рвал соединение
                    echo ": keep-alive\n\n";
                    flush();
                    continue;
                }

                if ($chunk->isLast()) {
                    break;
                }

                echo $chunk->getContent();
                flush();
            }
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
