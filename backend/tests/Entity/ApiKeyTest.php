<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\ApiKey;
use App\Service\ApiPresenter;
use PHPUnit\Framework\TestCase;

final class ApiKeyTest extends TestCase
{
    public function testReleaseExpiredLimitClearsStaleExhaustion(): void
    {
        $key = (new ApiKey())
            ->setIsExhausted(true)
            ->setRateLimitRemaining(0)
            ->setRateLimitReset(new \DateTimeImmutable('-1 minute'));

        self::assertTrue($key->isAvailable());
        self::assertTrue($key->releaseExpiredLimit());

        self::assertFalse($key->isExhausted());
        self::assertSame(ApiKey::REMAINING_UNKNOWN, $key->getRateLimitRemaining());
        self::assertNull($key->getRateLimitReset());
        self::assertTrue($key->isAvailable());
    }

    public function testReleaseExpiredLimitKeepsActiveWindow(): void
    {
        $key = (new ApiKey())
            ->setIsExhausted(true)
            ->setRateLimitRemaining(0)
            ->setRateLimitReset(new \DateTimeImmutable('+1 minute'));

        self::assertFalse($key->releaseExpiredLimit());
        self::assertTrue($key->isExhausted());
        self::assertSame(0, $key->getRateLimitRemaining());
        self::assertNotNull($key->getRateLimitReset());
        self::assertFalse($key->isAvailable());
    }

    public function testPresenterShowsGreenWhenResetWindowPassed(): void
    {
        $presenter = new ApiPresenter();

        $expired = (new ApiKey())
            ->setIsExhausted(true)
            ->setRateLimitRemaining(0)
            ->setRateLimitReset(new \DateTimeImmutable('-1 minute'));

        self::assertSame('green', $presenter->keyStatus($expired));

        $active = (new ApiKey())
            ->setIsExhausted(true)
            ->setRateLimitRemaining(0)
            ->setRateLimitReset(new \DateTimeImmutable('+1 minute'));

        self::assertSame('red', $presenter->keyStatus($active));

        $almostExhausted = (new ApiKey())->setRateLimitRemaining(3);
        self::assertSame('yellow', $presenter->keyStatus($almostExhausted));
    }
}
