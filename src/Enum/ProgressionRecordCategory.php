<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Catégories du tableau des hauts-faits de progression (#39). Les valeurs XP sont à maximiser,
 * les passages de palier sont des durées en secondes à minimiser.
 */
enum ProgressionRecordCategory: string
{
    case TotalXp = 'total_xp';
    case DailyAverageXp = 'daily_average_xp';
    case Rank1To2 = 'rank_1_to_2';
    case Rank2To3 = 'rank_2_to_3';
    case Rank3To4 = 'rank_3_to_4';
    case Rank4To5 = 'rank_4_to_5';
    case Rank5ToConstellation1 = 'rank_5_to_constellation_1';
    case Constellation1To2 = 'constellation_1_to_2';
    case Constellation2To3 = 'constellation_2_to_3';
    case Constellation3To4 = 'constellation_3_to_4';
    case Constellation4To5 = 'constellation_4_to_5';

    /** Nombre de hauts-faits conservés par catégorie. */
    public const int TOP_SIZE = 5;

    /** Libellé affiché dans le tableau des hauts-faits. */
    public function label(): string
    {
        return match ($this) {
            self::TotalXp => 'XP totale',
            self::DailyAverageXp => 'XP moyenne par jour',
            self::Rank1To2 => '1★ → 2★',
            self::Rank2To3 => '2★ → 3★',
            self::Rank3To4 => '3★ → 4★',
            self::Rank4To5 => '4★ → 5★',
            self::Rank5ToConstellation1 => '5★ → ✪1',
            self::Constellation1To2 => '✪1 → ✪2',
            self::Constellation2To3 => '✪2 → ✪3',
            self::Constellation3To4 => '✪3 → ✪4',
            self::Constellation4To5 => '✪4 → ✪5',
        };
    }

    /** Vrai pour les passages de palier, où la plus petite durée l'emporte. */
    public function fastest(): bool
    {
        return self::TotalXp !== $this && self::DailyAverageXp !== $this;
    }

    /** Passage qui se termine par l'obtention du rang `$newRank` (2 à 5). */
    public static function rankPassage(int $newRank): ?self
    {
        return match ($newRank) {
            2 => self::Rank1To2,
            3 => self::Rank2To3,
            4 => self::Rank3To4,
            5 => self::Rank4To5,
            default => null,
        };
    }

    /** Passage qui se termine par l'obtention de la constellation `$newConstellations` (1 à 5). */
    public static function constellationPassage(int $newConstellations): ?self
    {
        return match ($newConstellations) {
            1 => self::Rank5ToConstellation1,
            2 => self::Constellation1To2,
            3 => self::Constellation2To3,
            4 => self::Constellation3To4,
            5 => self::Constellation4To5,
            default => null,
        };
    }
}
