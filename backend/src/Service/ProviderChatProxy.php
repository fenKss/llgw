<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiKey;
use App\Entity\Provider;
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
 * Прямой чат с конкретным провайдером для админ-плейграунда.
 *
 * В отличие от ChatCompletionProxy здесь нет роутинга по пулу: запрос уходит
 * именно выбранному провайдеру, даже если модели нет в model_config. Это нужно,
 * чтобы можно было проверить любую модель из /models и затем добавить её в пул.
 *
 * Правила работы с ключами те же, что и в основном прокси:
 *   429 -> ключ помечается exhausted, берётся следующий;
 *   5xx/транспорт -> retry с backoff, затем следующий ключ.
 */
class ProviderChatProxy
{
    private const MAX_ATTEMPTS_PER_KEY = 2;
    private const DEFAULT_EXHAUST_SECONDS = 60;
    private const STREAM_TIMEOUT_SECONDS = 10.0;

    /** 502 — сломан шлюз провайдера: выключаем его на час, как в основном прокси. */
    private const PROVIDER_UNAVAILABLE_SECONDS = 3600;

    public function __construct(
        private RouterService $router,
        private UpstreamClient $upstream,
        private RateLimitParser $rateLimitParser,
        private HttpClientInterface $httpClient,
        private EntityManagerInterface $entityManager,
        private RequestLogger $requestLogger,
        private ReasoningPolicy $reasoningPolicy,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $payload тело запроса клиента (messages и доп. параметры)
     */
    public function handle(Provider $provider, array $payload, string $model, bool $stream): Response
    {
        $keys = $this->router->availableKeys($provider);

        if ($keys === []) {
            if ($provider->getApiKeys()->count() === 0) {
                return $this->error(
                    'У провайдера нет API-ключей: добавьте ключ в настройках провайдера',
                    'no_api_key',
                    Response::HTTP_BAD_REQUEST,
                );
            }

            return $this->error(
                'Все ключи провайдера исчерпаны или недоступны',
                'all_keys_exhausted',
                Response::HTTP_TOO_MANY_REQUESTS,
            );
        }

        // Настройка reasoning провайдера главнее полей клиента — как в основном прокси.
        $requestPayload = $this->reasoningPolicy->apply($payload, $provider);
        $requestPayload['model'] = $model;

        $lastError = null;
        $lastStatus = null;

        foreach ($keys as $apiKey) {
            for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS_PER_KEY; $attempt++) {
                $startedAt = microtime(true);

                try {
                    $response = $this->upstream->send($provider, $apiKey, $requestPayload, $stream);
                    $status = $response->getStatusCode();
                } catch (TransportExceptionInterface $exception) {
                    $lastError = $exception->getMessage();
                    $this->logAttempt($provider, $apiKey, $model, null, $startedAt, $stream, $lastError);
                    $this->logger->warning('Транспортная ошибка провайдера в чате', [
                        'provider' => $provider->getName(),
                        'key' => $apiKey->getKeyPreview(),
                        'model' => $model,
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
                    $resetAt = $this->latestOf(
                        $limit->resetAt,
                        $this->rateLimitParser->parseResetHint($body),
                    );

                    // 429 может относиться не к ключу, а только к конкретной
                    // модели. В этом случае ключ не выключаем: пробуем
                    // следующий, а если у всех та же история — отдаём 429.
                    if ($this->isModelScopedLimit($body)) {
                        $lastError = sprintf(
                            '429 по модели %s (ключ %s): лимит на модель',
                            $model,
                            $apiKey->getKeyPreview(),
                        );
                        $lastStatus = $status;
                        $this->logAttempt($provider, $apiKey, $model, $status, $startedAt, $stream, null, $body);

                        $this->logger->info('Лимит по модели в чате, пробуем следующий ключ', [
                            'provider' => $provider->getName(),
                            'key' => $apiKey->getKeyPreview(),
                            'model' => $model,
                        ]);

                        continue 2;
                    }

                    $apiKey
                        ->setIsExhausted(true)
                        ->setRateLimitRemaining(0)
                        ->setRateLimitReset(
                            $resetAt ?? new \DateTimeImmutable('+' . self::DEFAULT_EXHAUST_SECONDS . ' seconds'),
                        );
                    $this->entityManager->flush();

                    $lastError = sprintf(
                        '429 Too Many Requests (ключ %s)',
                        $apiKey->getKeyPreview(),
                    );
                    $lastStatus = $status;
                    $this->logAttempt($provider, $apiKey, $model, $status, $startedAt, $stream, null, $body);

                    $this->logger->info('Ключ помечен exhausted в чате', [
                        'provider' => $provider->getName(),
                        'key' => $apiKey->getKeyPreview(),
                        'model' => $model,
                        'reset_at' => $apiKey->getRateLimitReset()?->format(\DATE_ATOM),
                    ]);

                    // Переходим к следующему ключу этого же провайдера.
                    continue 2;
                }

                if ($status >= 500) {
                    $body = $this->readBody($response);
                    $lastError = sprintf(
                        'HTTP %d от провайдера (ключ %s)',
                        $status,
                        $apiKey->getKeyPreview(),
                    );
                    $lastStatus = $status;
                    $this->logAttempt($provider, $apiKey, $model, $status, $startedAt, $stream, null, $body);

                    if ($status === 502) {
                        $until = (new \DateTimeImmutable())->modify(
                            sprintf('+%d seconds', self::PROVIDER_UNAVAILABLE_SECONDS),
                        );
                        $provider->setUnavailableUntil($until);
                        $this->entityManager->flush();

                        $this->logger->warning('Провайдер отключён после HTTP 502 в чате', [
                            'provider' => $provider->getName(),
                            'model' => $model,
                            'unavailable_until' => $until->format(\DATE_ATOM),
                        ]);

                        return $this->error(
                            $lastError,
                            'provider_error',
                            $status,
                        );
                    }

                    $this->logger->warning('Ошибка провайдера в чате, retry', [
                        'provider' => $provider->getName(),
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
                    // Ошибка запроса: другой ключ не поможет, отдаём ответ как есть.
                    $body = $this->readBody($response);
                    $this->logAttempt($provider, $apiKey, $model, $status, $startedAt, $stream, null, $body);

                    return new Response($body ?? '', $status, $this->responseHeaders($response, $provider, $model) + [
                        'Content-Type' => $this->contentType($response),
                    ]);
                }

                $limit = $this->rateLimitParser->parse($headers);
                $this->recordSuccess($apiKey, $limit);
                $this->logAttempt($provider, $apiKey, $model, $status, $startedAt, $stream);

                $contentType = $this->contentType($response);

                if ($stream && str_contains(strtolower($contentType), 'text/event-stream')) {
                    return $this->streamResponse($response, $provider, $model, $contentType);
                }

                $body = $this->readBody($response) ?? '';

                return new Response($body, $status, $this->responseHeaders($response, $provider, $model) + [
                    'Content-Type' => $contentType,
                ]);
            }
        }

        if ($lastStatus !== null && $lastStatus >= 500) {
            return $this->error(
                $lastError ?? 'Провайдер вернул ошибку',
                'provider_error',
                $lastStatus,
            );
        }

        return $this->error(
            $lastError !== null
                ? 'Не удалось получить ответ: ' . $lastError
                : 'Все ключи провайдера исчерпаны или недоступны',
            'all_keys_exhausted',
            Response::HTTP_TOO_MANY_REQUESTS,
        );
    }

    private function recordSuccess(ApiKey $apiKey, RateLimitInfo $limit): void
    {
        // Ответ пришёл — значит провайдер жив; ручной тест в плейграунде
        // снимает кулдаун, выставленный после 502.
        $apiKey->getProvider()?->setUnavailableUntil(null);

        $apiKey->touch();

        if ($limit->hasRemaining()) {
            $apiKey->setRateLimitRemaining($limit->remaining);
            $apiKey->setRateLimitReset(
                $limit->resetAt ?? ($limit->remaining > 0
                    ? null
                    : new \DateTimeImmutable('+' . self::DEFAULT_EXHAUST_SECONDS . ' seconds')),
            );

            if ($limit->remaining > 0) {
                $apiKey->setIsExhausted(false);
            }
        }

        $this->entityManager->flush();
    }

    private function streamResponse(
        ResponseInterface $response,
        Provider $provider,
        string $model,
        string $contentType,
    ): Response {
        $streamed = new StreamedResponse(function () use ($response, $provider, $model): void {
            try {
                foreach ($this->httpClient->stream($response, self::STREAM_TIMEOUT_SECONDS) as $chunk) {
                    if ($chunk->isTimeout()) {
                        // SSE-комментарий-keepalive, чтобы прокси не рвал соединение.
                        echo ": keep-alive\n\n";
                        flush();
                        continue;
                    }

                    if ($chunk->isLast()) {
                        break;
                    }

                    $content = $chunk->getContent();
                    if ($content !== '') {
                        echo $content;
                        flush();
                    }
                }
            } catch (TransportExceptionInterface $exception) {
                $this->logger->warning('Обрыв SSE-потока провайдера в чате', [
                    'provider' => $provider->getName(),
                    'model' => $model,
                    'error' => $exception->getMessage(),
                ]);

                echo 'data: ' . json_encode([
                    'error' => [
                        'message' => 'Поток провайдера прерван: ' . $exception->getMessage(),
                        'type' => 'upstream_error',
                        'code' => 'stream_interrupted',
                    ],
                ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n\n";
                flush();
            }
        }, $response->getStatusCode(), $this->responseHeaders($response, $provider, $model) + [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);

        $streamed->headers->remove('Expires');

        return $streamed;
    }

    private function contentType(ResponseInterface $response): string
    {
        return $response->getHeaders(false)['content-type'][0] ?? 'application/json';
    }

    /**
     * @return array<string, string>
     */
    private function responseHeaders(ResponseInterface $response, Provider $provider, string $model): array
    {
        $headers = [
            'X-Llgw-Provider' => $this->headerValue($provider->getName()),
            'X-Llgw-Model' => $this->headerValue($model),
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

    private function headerValue(string $value): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $value) === 1 ? $value : rawurlencode($value);
    }

    private function logAttempt(
        Provider $provider,
        ApiKey $apiKey,
        string $model,
        ?int $status,
        float $startedAt,
        bool $stream,
        ?string $error = null,
        ?string $body = null,
    ): void {
        $this->requestLogger->log(
            $provider,
            $apiKey,
            RequestLog::ACTION_CHAT,
            $model,
            $status,
            $startedAt,
            $stream,
            $error,
            $body,
        );
    }

    private function readBody(ResponseInterface $response): ?string
    {
        try {
            return $response->getContent(false);
        } catch (TransportExceptionInterface) {
            return null;
        }
    }

    private function latestOf(?\DateTimeImmutable $first, ?\DateTimeImmutable $second): ?\DateTimeImmutable
    {
        if ($first === null || $second === null) {
            return $first ?? $second;
        }

        return $first > $second ? $first : $second;
    }

    /**
     * 429, который относится только к запрошенной модели у аккаунта,
     * а не ко всему ключу (та же эвристика, что в ChatCompletionProxy).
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
