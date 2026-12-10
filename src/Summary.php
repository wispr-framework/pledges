<?php

declare(strict_types=1);

namespace Wispr\Pledges;

/** Where a gift stands: what was promised, what arrived, what is missing. */
final readonly class Summary
{
    public function __construct(
        public int $targetMinor,
        public int $pledgedMinor,
        public int $paidMinor,
        public int $contributors,
    ) {
    }

    public function remainingMinor(): int
    {
        return max(0, $this->targetMinor - $this->pledgedMinor);
    }

    public function funded(): bool
    {
        return $this->pledgedMinor >= $this->targetMinor && $this->targetMinor > 0;
    }

    public function settled(): bool
    {
        return $this->paidMinor >= $this->targetMinor && $this->targetMinor > 0;
    }

    public function percent(): int
    {
        if ($this->targetMinor <= 0) {
            return 0;
        }

        return (int) min(100, (int) round($this->pledgedMinor * 100 / $this->targetMinor));
    }

    /** @return array{target: string, pledged: string, paid: string, remaining: string} */
    public function amounts(): array
    {
        $format = static fn (int $minor): string => number_format($minor / 100, 2, '.', ' ');

        return [
            'target' => $format($this->targetMinor),
            'pledged' => $format($this->pledgedMinor),
            'paid' => $format($this->paidMinor),
            'remaining' => $format($this->remainingMinor()),
        ];
    }
}
