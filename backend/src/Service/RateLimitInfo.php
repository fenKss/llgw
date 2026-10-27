<?php

declare(strict_types=1);

namespace App\Service;

final class RateLimitInfo
{
    public function __construct(
        public readonly ?int $remaining = null,
        public readonly ?\DateTimeImmutable $resetAt = null,
        public readonly ?int $limit = null,
    ) {
    }

    public function hasRemaining(): bool
    {
        return $this->remaining !== null;
    }
}
