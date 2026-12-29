<?php

declare(strict_types=1);

namespace App\Progression;

final readonly class XpAwardContext
{
    /** α en centièmes ; doit diviser 10 000. */
    private const int MENTION_PENALTY_ALPHA = 50;

    /** @param list<string> $roleIds */
    private function __construct(
        private bool $boosting,
        private array $roleIds,
        private ?int $messageLength,
        private ?int $channelMessageCount,
        private bool $mentionPenalty,
        private bool $solo,
        private bool $streaming,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(string $source, array $payload): ?self
    {
        $boosting = $payload['boosting'] ?? null;
        $roleIds = $payload['role_ids'] ?? [];
        $length = $payload['message_length'] ?? null;
        $count = $payload['channel_message_count'] ?? null;
        $mentionPenalty = $payload['mention_penalty'] ?? false;
        $solo = $payload['solo'] ?? false;
        $streaming = $payload['streaming'] ?? false;
        if (!\is_bool($solo) || !\is_bool($streaming) || ('voice' !== $source && ($solo || $streaming))) {
            return null;
        }
        if (!\is_bool($boosting) || !\is_bool($mentionPenalty) || !\is_array($roleIds) || !array_is_list($roleIds)) {
            return null;
        }
        foreach ($roleIds as $roleId) {
            if (!\is_string($roleId) || !preg_match('/^[0-9]{1,32}$/D', $roleId)) {
                return null;
            }
        }
        if ('message' === $source) {
            if (!\is_int($length) || $length < 1 || !\is_int($count) || $count < 0) {
                return null;
            }
        } elseif (null !== $length || null !== $count || $mentionPenalty) {
            return null;
        }

        return new self($boosting, $roleIds, $length, $count, $mentionPenalty, $solo, $streaming);
    }

    /** Seule personne humaine du salon vocal. */
    public function solo(): bool
    {
        return $this->solo;
    }

    /** Partage d'écran en cours pendant la période vocale. */
    public function streaming(): bool
    {
        return $this->streaming;
    }

    /** @param list<array{role_id: string, bonus_cents: int}> $roleBonuses */
    public function gain(int $base, array $roleBonuses = []): int
    {
        $coefficient = (null === $this->messageLength || null === $this->channelMessageCount)
            ? 100
            : $this->weight($this->messageLength) + $this->weight($this->channelMessageCount);
        $roleBonus = 0;
        foreach ($roleBonuses as $rule) {
            if (\in_array($rule['role_id'], $this->roleIds, true)) {
                $roleBonus = max($roleBonus, $rule['bonus_cents']);
            }
        }
        $coefficient += ($this->boosting ? 150 : 0) + $roleBonus;

        // α s'applique au gain total, arrondi une seule fois : base × coefficient / 100 × α / 100.
        $divisor = $this->mentionPenalty ? intdiv(100 * 100, self::MENTION_PENALTY_ALPHA) : 100;
        $whole = intdiv($base, $divisor);
        $remainder = intdiv(($base % $divisor) * $coefficient + intdiv($divisor, 2), $divisor);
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
