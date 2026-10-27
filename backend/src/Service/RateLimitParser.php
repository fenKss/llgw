<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Разбор заголовков rate limit от провайдеров.
 *
 * Поддерживаются варианты OpenAI (x-ratelimit-*) и Anthropic/OpenRouter
 * (ratelimit-remaining / anthropic-ratelimit-*), а также Retry-After.
 */
class RateLimitParser
{
    /**
     * @param array<string, string|string[]> $headers
     */
    public function parse(array $headers): RateLimitInfo
    {
        $headers = $this->normalize($headers);

        $remaining = $this->firstInt($headers, [
            'x-ratelimit-remaining',
            'x-ratelimit-remaining-requests',
            'ratelimit-remaining',
            'anthropic-ratelimit-requests-remaining',
        ]);

        $resetAt = $this->parseReset($this->first($headers, [
            'x-ratelimit-reset',
            'x-ratelimit-reset-requests',
            'ratelimit-reset',
            'anthropic-ratelimit-requests-reset',
        ]));

        $retryAfter = $this->first($headers, ['retry-after']);
        if ($resetAt === null && $retryAfter !== null) {
            $resetAt = $this->parseReset($retryAfter);
        }

        $limit = $this->firstInt($headers, [
            'x-ratelimit-limit',
            'x-ratelimit-limit-requests',
            'ratelimit-limit',
        ]);

        return new RateLimitInfo($remaining, $resetAt, $limit);
    }

    /**
     * Пытается понять точное время сброса лимита из тела ответа об ошибке.
     *
     * Заголовки часто врут «примерно»: например, Token Harbor отвечает
     * `Retry-After: 3600`, а реальный сброс бесплатного лимита — через 7-дневное
     * окно, время которого указано только в тексте ошибки:
     *
     *   "Your next rolling 7-day period starts on 27 Oct 2026 at 09:17 UTC."
     *
     * Поддерживаются:
     *   - JSON-поля вида retry_after / reset_at / resets_at / available_at и т.п.;
     *   - ISO 8601 и человекочитаемые даты ("27 Oct 2026 at 09:17 UTC",
     *     "Oct 27, 2026 09:17 UTC");
     *   - относительные "in 5 hours" / "in 30 minutes".
     *
     * Берётся самое раннее будущее время в пределах 32 дней. Даты без времени
     * и даты в прошлом игнорируются — это почти наверняка не про сброс лимита.
     */
    public function parseResetHint(?string $body, ?\DateTimeImmutable $now = null): ?\DateTimeImmutable
    {
        $body = $body !== null ? trim($body) : '';
        if ($body === '') {
            return null;
        }

        $now ??= new \DateTimeImmutable();
        $absolute = [];
        $relative = [];

        $payload = json_decode($body, true);
        if (is_array($payload)) {
            $this->collectResetFields($payload, $absolute, $relative, $now);
            $strings = [];
            $this->collectStrings($payload, $strings);
        } else {
            $strings = [$body];
        }

        foreach ($strings as $text) {
            if (preg_match('/reset|restart|starts?|available|retry|period|allowance|until|expire|quota|limit/i', $text) !== 1) {
                continue;
            }

            $this->collectRelativeHints($text, $relative, $now);
            $this->collectAbsoluteHints($text, $absolute);
        }

        // Явное абсолютное время (поле JSON или дата в тексте) надёжнее, чем
        // «через сколько»: Retry-After и «in N hours» — это лишь оценка.
        return $this->earliestFuture($absolute, $now) ?? $this->earliestFuture($relative, $now);
    }

    /**
     * @param list<\DateTimeImmutable> $candidates
     */
    private function earliestFuture(array $candidates, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $future = array_values(array_filter(
            $candidates,
            static fn (\DateTimeImmutable $at): bool => $at > $now->modify('+1 second')
                && $at < $now->modify('+32 days'),
        ));

        if ($future === []) {
            return null;
        }

        usort($future, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => $a <=> $b);

        return $future[0];
    }

    /**
     * Явные поля JSON — самый надёжный источник.
     *
     * @param array<mixed>             $payload
     * @param list<\DateTimeImmutable> $absolute
     * @param list<\DateTimeImmutable> $relative
     */
    private function collectResetFields(array $payload, array &$absolute, array &$relative, \DateTimeImmutable $now): void
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $this->collectResetFields($value, $absolute, $relative, $now);
                continue;
            }

            if (!is_string($key)) {
                continue;
            }

            $absoluteKey = preg_match(
                '/^(reset_?at|resets?_?at|reset_?time|next_?reset(_?at)?|available_?at|retry_?at|window_?resets?_?at|reset)$/i',
                $key,
            ) === 1;

            $relativeKey = preg_match('/^(retry_?after(_?seconds)?|retry_?after_?ms|wait_?seconds?)$/i', $key) === 1;

            if (!$absoluteKey && !$relativeKey) {
                continue;
            }

            $candidate = $this->parseResetValue($value, $now);
            if ($candidate === null) {
                continue;
            }

            if ($absoluteKey) {
                $absolute[] = $candidate;
            } else {
                $relative[] = $candidate;
            }
        }
    }

    private function parseResetValue(mixed $value, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            $number = (float) $value;

            // Unix timestamp или длительность в секундах.
            if ($number > 1_000_000_000) {
                return $now->setTimestamp((int) $number);
            }

            return $number > 0 ? $now->modify(sprintf('+%d seconds', (int) ceil($number))) : null;
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return $this->toDateTime($value);
    }

    /** @param array<mixed> $payload @param list<string> $strings */
    private function collectStrings(array $payload, array &$strings): void
    {
        foreach ($payload as $value) {
            if (is_array($value)) {
                $this->collectStrings($value, $strings);
            } elseif (is_string($value)) {
                $strings[] = $value;
            }
        }
    }

    /**
     * @param list<\DateTimeImmutable> $candidates
     */
    private function collectRelativeHints(string $text, array &$candidates, \DateTimeImmutable $now): void
    {
        if (preg_match_all(
            '/\bin\s+(?:about\s+)?(\d+)\s*(seconds?|minutes?|hours?|days?|weeks?)\b/i',
            $text,
            $matches,
            \PREG_SET_ORDER,
        ) === false) {
            return;
        }

        foreach ($matches as $match) {
            $unit = match (strtolower(rtrim($match[2], 's'))) {
                'second' => 'seconds',
                'minute' => 'minutes',
                'hour' => 'hours',
                'day' => 'days',
                'week' => 'weeks',
            };

            $candidates[] = $now->modify(sprintf('+%d %s', (int) $match[1], $unit));
        }
    }

    /**
     * @param list<\DateTimeImmutable> $candidates
     */
    private function collectAbsoluteHints(string $text, array &$candidates): void
    {
        $patterns = [
            // 2026-10-27T09:17:00Z, 2026-10-27 09:17:00+02:00
            '/\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?/',
            // 27 Oct 2026 at 09:17 UTC, 27 October 2026, 09:17:00 GMT
            '/\b\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\.?\s+\d{4}\s*,?\s*(?:at\s+)?\d{1,2}:\d{2}(?::\d{2})?(?:\s*(?:UTC|GMT|Z))?\b/i',
            // Oct 27, 2026 at 09:17 UTC
            '/\b(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\.?\s+\d{1,2},?\s+\d{4}\s*,?\s*(?:at\s+)?\d{1,2}:\d{2}(?::\d{2})?(?:\s*(?:UTC|GMT|Z))?\b/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches) === false) {
                continue;
            }

            foreach ($matches[0] as $match) {
                $date = $this->toDateTime($match);
                if ($date !== null) {
                    $candidates[] = $date;
                }
            }
        }
    }

    private function toDateTime(string $raw): ?\DateTimeImmutable
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        // PHP 8.3 не понимает "27 Oct 2026 at 09:17 UTC": "at" принимается
        // за аббревиатуру часового пояса. Убираем связку.
        $raw = (string) preg_replace('/\s+at\s+/i', ' ', $raw);

        try {
            return new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /** @param array<string, mixed> $headers @return array<string, string> */
    private function normalize(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                $value = $value[0] ?? null;
            }
            if ($value === null) {
                continue;
            }
            $normalized[strtolower((string) $name)] = trim((string) $value);
        }

        return $normalized;
    }

    /** @param array<string, string> $headers @param string[] $names */
    private function first(array $headers, array $names): ?string
    {
        foreach ($names as $name) {
            if (isset($headers[$name]) && $headers[$name] !== '') {
                return $headers[$name];
            }
        }

        return null;
    }

    /** @param array<string, string> $headers @param string[] $names */
    private function firstInt(array $headers, array $names): ?int
    {
        $value = $this->first($headers, $names);
        if ($value === null || !is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Заголовки встречаются в трёх видах:
     *  - unix timestamp (OpenAI: "1721040000");
     *  - количество секунд ("30");
     *  - человекочитаемая длительность ("6m0s", "1s", "1h30m").
     */
    private function parseReset(?string $raw): ?\DateTimeImmutable
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            $value = (float) $raw;
            if ($value > 1_000_000_000) {
                return (new \DateTimeImmutable())->setTimestamp((int) $value);
            }

            return new \DateTimeImmutable(sprintf('+%d seconds', (int) ceil($value)));
        }

        if (preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:([\d.]+)s)?$/', $raw, $m) && ($m[0] ?? '') !== '') {
            $seconds = ((int) ($m[1] ?? 0)) * 3600
                + ((int) ($m[2] ?? 0)) * 60
                + (int) ceil((float) ($m[3] ?? 0));

            return new \DateTimeImmutable(sprintf('+%d seconds', max(1, $seconds)));
        }

        try {
            return new \DateTimeImmutable($raw);
        } catch (\Exception) {
            return null;
        }
    }
}
