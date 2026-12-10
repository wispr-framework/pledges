<?php

declare(strict_types=1);

namespace Wispr\Pledges;

/** One promise: someone said they will pay part of a gift. */
final readonly class Pledge
{
    public function __construct(
        public int $id,
        public int $targetId,
        public string $name,
        public ?string $email,
        public int $amountMinor,
        public string $currency,
        public string $token,
        public string $status,
        public string $createdAt,
        public ?string $paidAt = null,
    ) {
    }

    public function isPaid(): bool
    {
        return $this->status === self::PAID;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    public function amount(): string
    {
        return number_format($this->amountMinor / 100, 2, '.', ' ');
    }

    public const PLEDGED = 'pledged';
    public const PAID = 'paid';
    public const CANCELLED = 'cancelled';
}
