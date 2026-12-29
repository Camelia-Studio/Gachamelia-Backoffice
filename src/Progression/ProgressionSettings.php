<?php

declare(strict_types=1);

namespace App\Progression;

final class ProgressionSettings
{
    public const int VOICE_INTERVAL_MINUTES = 5;
    public const int MAX_ROLE_BONUS_CENTS = 2_147_483_647;

    public const array DEFAULTS = [
        'rank_ids' => [null, null, null, null, null],
        'thresholds' => [10000, 150000, 450000, 960000],
        'quarter_percentages' => [20, 40, 60, 80],
        'constellation_threshold' => 1111111,
        'message_xp' => 7,
        'voice_xp' => 15,
        'voice_solo_xp' => 3,
        'voice_stream_bonus_xp' => 5,
        'voice_interval_minutes' => self::VOICE_INTERVAL_MINUTES,
        'message_channel_ids' => [],
        'voice_channel_ids' => [],
        'excluded_message_prefixes' => [],
        'role_xp_bonuses' => [],
    ];

    /**
     * @param array<string, mixed> $input
     *
     * @return array{rank_ids: list<int|null>, thresholds: list<int>, quarter_percentages: list<int>, constellation_threshold: int, message_xp: int, voice_xp: int, voice_solo_xp: int, voice_stream_bonus_xp: int, voice_interval_minutes: int, message_channel_ids: list<string>, voice_channel_ids: list<string>, excluded_message_prefixes: list<string>, role_xp_bonuses: list<array{role_id: string, bonus_cents: int}>}|null
     */
    public static function validate(array $input): ?array
    {
        $rankIds = $input['rank_ids'] ?? null;
        $thresholds = $input['thresholds'] ?? null;
        $quarters = $input['quarter_percentages'] ?? null;
        if (!\is_array($rankIds) || 5 !== \count($rankIds) || !\is_array($thresholds) || 4 !== \count($thresholds)
            || !\is_array($quarters) || 4 !== \count($quarters)) {
            return null;
        }

        $rankIds = array_values($rankIds);
        foreach ($rankIds as $rankId) {
            if (!\is_int($rankId) && null !== $rankId) {
                return null;
            }
            if (\is_int($rankId) && $rankId <= 0) {
                return null;
            }
        }
        $configured = array_filter($rankIds, static fn (?int $id): bool => null !== $id);
        if (\count(array_unique($configured)) !== \count($configured)) {
            return null;
        }

        foreach ($thresholds as $threshold) {
            if (!\is_int($threshold) || $threshold <= 0) {
                return null;
            }
        }
        $previous = 0;
        foreach ($quarters as $quarter) {
            if (!\is_int($quarter) || $quarter <= $previous || $quarter >= 100) {
                return null;
            }
            $previous = $quarter;
        }
        foreach (['constellation_threshold', 'message_xp', 'voice_xp'] as $key) {
            if (!\is_int($input[$key] ?? null) || $input[$key] <= 0) {
                return null;
            }
        }
        // Absents des réglages enregistrés avant leur ajout : la valeur par défaut s'applique.
        $soloXp = $input['voice_solo_xp'] ?? self::DEFAULTS['voice_solo_xp'];
        $streamBonus = $input['voice_stream_bonus_xp'] ?? self::DEFAULTS['voice_stream_bonus_xp'];
        if (!\is_int($soloXp) || $soloXp <= 0 || !\is_int($streamBonus) || $streamBonus < 0) {
            return null;
        }
        foreach (['message_channel_ids', 'voice_channel_ids'] as $key) {
            $ids = $input[$key] ?? [];
            if (!\is_array($ids) || !array_is_list($ids) || \count($ids) !== \count(array_unique($ids))) {
                return null;
            }
            foreach ($ids as $id) {
                if (!\is_string($id) || !preg_match('/^[0-9]{1,32}$/D', $id)) {
                    return null;
                }
            }
        }
        $prefixes = $input['excluded_message_prefixes'] ?? [];
        if (!\is_array($prefixes) || !array_is_list($prefixes) || \count($prefixes) > 20) {
            return null;
        }
        foreach ($prefixes as $prefix) {
            if (!\is_string($prefix) || 1 !== preg_match('/^\S{1,20}$/uD', $prefix)) {
                return null;
            }
        }
        $roleBonuses = $input['role_xp_bonuses'] ?? [];
        if (!\is_array($roleBonuses) || !array_is_list($roleBonuses)) {
            return null;
        }
        $configuredRoles = [];
        foreach ($roleBonuses as $rule) {
            $roleId = $rule['role_id'] ?? null;
            $bonus = $rule['bonus_cents'] ?? null;
            if (!\is_string($roleId) || !preg_match('/^[0-9]{1,32}$/D', $roleId) || isset($configuredRoles[$roleId])
                || !\is_int($bonus) || $bonus < 0 || $bonus > self::MAX_ROLE_BONUS_CENTS) {
                return null;
            }
            $configuredRoles[$roleId] = true;
        }

        return [
            'rank_ids' => $rankIds,
            'thresholds' => array_values($thresholds),
            'quarter_percentages' => array_values($quarters),
            'constellation_threshold' => $input['constellation_threshold'],
            'message_xp' => $input['message_xp'],
            'voice_xp' => $input['voice_xp'],
            'voice_solo_xp' => $soloXp,
            'voice_stream_bonus_xp' => $streamBonus,
            'voice_interval_minutes' => self::VOICE_INTERVAL_MINUTES,
            'message_channel_ids' => $input['message_channel_ids'] ?? [],
            'voice_channel_ids' => $input['voice_channel_ids'] ?? [],
            'excluded_message_prefixes' => array_values(array_unique($prefixes)),
            'role_xp_bonuses' => $roleBonuses,
        ];
    }
}
