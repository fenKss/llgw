<?php

declare(strict_types=1);

/**
 * Мини-провайдер для локальной проверки роутинга/failover.
 *
 * Запуск (внутри контейнера backend):
 *   php -S 0.0.0.0:9099 tests/mock/provider.php
 *
 * Поведение зависит от ключа:
 *   key-a-1     -> 429 (лимит исчерпан), Retry-After: 30
 *   key-a-2     -> 200 + X-RateLimit-Remaining: 42
 *   key-b-1     -> 200 + X-RateLimit-Remaining: 7
 *   key-500-1   -> 500 (проверка retry/backoff)
 *   key-free-tier -> 429 + Retry-After: 3600, точное время сброса только в теле
 *   key-sse-error -> 200 SSE с ошибкой в первом событии (Routeway)
 *   key-json-error -> 200 JSON с ошибкой в теле
 *   любой иной  -> 200 + X-RateLimit-Remaining: 100
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/health') {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'ok']);
    return;
}

if (!str_ends_with($path, '/chat/completions')) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'Not found: ' . $path]]);
    return;
}

$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$key = str_starts_with($authorization, 'Bearer ') ? substr($authorization, 7) : '';
$body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
$model = $body['model'] ?? 'unknown';
$stream = (bool) ($body['stream'] ?? false);

if ($key === 'key-a-1' || $key === 'key-500-1' && false) {
    http_response_code(429);
    header('Content-Type: application/json');
    header('Retry-After: 30');
    header('X-RateLimit-Limit: 100');
    header('X-RateLimit-Remaining: 0');
    echo json_encode([
        'error' => ['message' => 'Rate limit exceeded', 'type' => 'rate_limit_error', 'code' => 'rate_limit'],
        'key' => $key,
    ]);
    return;
}

if ($key === 'key-500-1') {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'Internal mock error', 'key' => $key]]);
    return;
}

// Исчерпан бесплатный лимит: Retry-After даёт грубый час, а точное время
// сброса указано только в тексте — как у Token Harbor.
if ($key === 'key-free-tier') {
    $next = (new DateTimeImmutable('+7 days', new DateTimeZone('UTC')))->setTime(9, 17);

    http_response_code(429);
    header('Content-Type: application/json');
    header('Retry-After: 3600');
    echo json_encode([
        'error' => [
            'message' => sprintf(
                "You've used this period's free allowance. Your next rolling 7-day period starts on %s at %s UTC.",
                $next->format('j M Y'),
                $next->format('H:i'),
            ),
            'type' => 'free_tier_limit_reached',
            'code' => 'free_tier_limit_reached',
        ],
    ]);
    return;
}

// SSE 200 с ошибкой в первом событии (Routeway)
if ($key === 'key-sse-error') {
    http_response_code(200);
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    echo 'data: ' . json_encode([
        'error' => [
            'message' => 'Unable to process your request right now.',
            'type' => 'service_unavailable_error',
            'code' => 'bad_gateway',
            'status_code' => 502,
        ],
    ]) . "\n\n";
    echo "data: [DONE]\n\n";
    flush();
    return;
}

// JSON 200 с ошибкой в теле
if ($key === 'key-json-error') {
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => [
            'message' => 'Invalid request format.',
            'type' => 'invalid_request_error',
            'code' => 'bad_request',
            'status_code' => 400,
        ],
    ]);
    return;
}

$remaining = match ($key) {
    'key-a-2' => 42,
    'key-b-1' => 7,
    default => 100,
};

header('X-RateLimit-Limit: 100');
header('X-RateLimit-Remaining: ' . $remaining);
header('X-RateLimit-Reset: 60');

if ($stream) {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');

    $chunks = [
        ['id' => 'chatcmpl-mock', 'object' => 'chat.completion.chunk', 'model' => $model, 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => 'Hel']]]],
        ['id' => 'chatcmpl-mock', 'object' => 'chat.completion.chunk', 'model' => $model, 'choices' => [['index' => 0, 'delta' => ['content' => 'lo']]]],
        ['id' => 'chatcmpl-mock', 'object' => 'chat.completion.chunk', 'model' => $model, 'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
    ];

    foreach ($chunks as $chunk) {
        echo 'data: ' . json_encode($chunk) . "\n\n";
        flush();
        usleep(50_000);
    }

    echo "data: [DONE]\n\n";
    flush();
    return;
}

header('Content-Type: application/json');
echo json_encode([
    'id' => 'chatcmpl-mock',
    'object' => 'chat.completion',
    'created' => time(),
    'model' => $model,
    'provider_info' => ['key' => $key, 'remaining' => $remaining],
    'choices' => [[
        'index' => 0,
        'message' => ['role' => 'assistant', 'content' => 'Hello from mock (' . $key . '), model ' . $model],
        'finish_reason' => 'stop',
    ]],
    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
]);
