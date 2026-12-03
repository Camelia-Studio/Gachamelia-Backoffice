<?php

declare(strict_types=1);

namespace App\Progression;

final readonly class XpAwardContext
{
    private const array DONOR_COEFFICIENTS = [0, 110, 120, 150, 200];

    private function __construct(
        private bool $boosting,
        private int $donorTier,
        private ?int $messageLength,
        private ?int $channelMessageCount,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(string $source, array $payload): ?self
    {
        $boosting = $payload['boosting'] ?? null;
        $donorTier = $payload['donor_tier'] ?? null;
        $length = $payload['message_length'] ?? null;
        $count = $payload['channel_message_count'] ?? null;
        if (!\is_bool($boosting) || !\is_int($donorTier) || !isset(self::DONOR_COEFFICIENTS[$donorTier])) {
            return null;
        }
        if ('message' === $source) {
            if (!\is_int($length) || $length < 1 || !\is_int($count) || $count < 0) {
                return null;
            }
        } elseif (null !== $length || null !== $count) {
            return null;
        }

        return new self($boosting, $donorTier, $length, $count);
    }

    public function gain(int $base): int
    {
        $coefficient = (null === $this->messageLength || null === $this->channelMessageCount)
            ? 100
            : $this->weight($this->messageLength) + $this->weight($this->channelMessageCount);
        $coefficient += ($this->boosting ? 150 : 0) + self::DONOR_COEFFICIENTS[$this->donorTier];

        $whole = intdiv($base, 100);
        $remainder = intdiv(($base % 100) * $coefficient + 50, 100);
        if ($whole > intdiv(PHP_INT_MAX - $remainder, $coefficient)) {
            throw new \DomainException('xp_gain_out_of_range');
        }

        return max(1, $whole * $coefficient + $remainder);
    }

    private function weight(int $value): int
    {
        return match (true) {
            $value <= 100 => 200 - $value,
            $value <= 285 => (int) round(10000 / $value),
            default => 35,
        };
    }
}
