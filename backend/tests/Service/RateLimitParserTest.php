<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\RateLimitParser;
use PHPUnit\Framework\TestCase;

final class RateLimitParserTest extends TestCase
{
    private RateLimitParser $parser;

    protected function setUp(): void
    {
        $this->parser = new RateLimitParser();
    }

    public function testParsesOpenAiHeaders(): void
    {
        $info = $this->parser->parse([
            'x-ratelimit-limit' => '10000',
            'x-ratelimit-remaining' => '42',
            'x-ratelimit-reset' => '120',
        ]);

        self::assertSame(10000, $info->limit);
        self::assertSame(42, $info->remaining);
        self::assertNotNull($info->resetAt);

        $diff = $info->resetAt->getTimestamp() - time();
        self::assertGreaterThanOrEqual(118, $diff);
        self::assertLessThanOrEqual(121, $diff);
    }

    public function testParsesUnixTimestampReset(): void
    {
        $reset = time() + 3600;

        $info = $this->parser->parse(['x-ratelimit-reset' => (string) $reset]);

        self::assertSame($reset, $info->resetAt?->getTimestamp());
    }

    public function testParsesHumanReadableResetFromAnthropic(): void
    {
        $info = $this->parser->parse([
            'anthropic-ratelimit-requests-remaining' => '0',
            'anthropic-ratelimit-requests-reset' => '1m30s',
        ]);

        self::assertSame(0, $info->remaining);

        $diff = $info->resetAt->getTimestamp() - time();
        self::assertGreaterThanOrEqual(88, $diff);
        self::assertLessThanOrEqual(91, $diff);
    }

    public function testRetryAfterIsUsedWhenResetHeaderIsMissing(): void
    {
        $info = $this->parser->parse(['retry-after' => '30']);

        self::assertNull($info->remaining);
        self::assertGreaterThanOrEqual(28, $info->resetAt->getTimestamp() - time());
    }

    public function testHeaderNamesAreCaseInsensitiveAndArrayValuesAreSupported(): void
    {
        $info = $this->parser->parse([
            'X-RateLimit-Remaining' => ['7', '7'],
        ]);

        self::assertSame(7, $info->remaining);
    }

    public function testUnknownHeadersReturnNulls(): void
    {
        $info = $this->parser->parse(['content-type' => 'application/json']);

        self::assertNull($info->remaining);
        self::assertNull($info->resetAt);
        self::assertNull($info->limit);
        self::assertFalse($info->hasRemaining());
    }

    public function testResetHintParsesTokenHarborFreeAllowanceMessage(): void
    {
        $body = json_encode([
            'error' => [
                'message' => "You've used this period's free allowance. Your next rolling 7-day period starts on 27 Oct 2026 at 09:17 UTC. Use the paid model 'mimo-v2.6-flash' to keep going, or subscribe to a Token Harbor Pass for a recurring included allowance across more models. https://tokenharbor.ai/pricing",
                'type' => 'free_tier_limit_reached',
                'code' => 'free_tier_limit_reached',
            ],
        ], \JSON_THROW_ON_ERROR);

        $resetAt = $this->parser->parseResetHint($body, $this->now());

        self::assertNotNull($resetAt);
        self::assertSame('2026-10-27T09:17:00+00:00', $resetAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    public function testResetHintParsesIsoDateTime(): void
    {
        $resetAt = $this->parser->parseResetHint(
            '{"error":{"message":"Quota exceeded, resets at 2026-11-05T12:30:00Z"}}',
            $this->now(),
        );

        self::assertSame('2026-11-05T12:30:00+00:00', $resetAt?->format(\DATE_ATOM));
    }

    public function testResetHintPrefersJsonResetFields(): void
    {
        $resetAt = $this->parser->parseResetHint(
            '{"error":{"resets_at":"2026-11-05T12:30:00Z","retry_after":60}}',
            $this->now(),
        );

        self::assertSame('2026-11-05T12:30:00+00:00', $resetAt?->format(\DATE_ATOM));
    }

    public function testResetHintSupportsRelativePhrasing(): void
    {
        $resetAt = $this->parser->parseResetHint(
            '{"error":{"message":"Rate limit exceeded, retry in 2 hours"}}',
            $this->now(),
        );

        self::assertSame(
            $this->now()->modify('+2 hours')->getTimestamp(),
            $resetAt?->getTimestamp(),
        );
    }

    public function testResetHintIgnoresPastDatesAndDatesWithoutTime(): void
    {
        self::assertNull($this->parser->parseResetHint(
            '{"error":{"message":"Your next reset happened on 01 Jan 2025 at 10:00 UTC."}}',
            $this->now(),
        ));
        self::assertNull($this->parser->parseResetHint('{"error":{"message":"Сброс 27 Oct 2026."}}', $this->now()));
        self::assertNull($this->parser->parseResetHint('not a json at all', $this->now()));
        self::assertNull($this->parser->parseResetHint(null, $this->now()));
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-10-27 07:20:00', new \DateTimeZone('UTC'));
    }
}
