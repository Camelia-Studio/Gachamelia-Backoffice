<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Catégories du tableau des hauts-faits de progression (#39). L'XP totale est à maximiser ; les passages
 * de palier sont des durées en secondes à minimiser ; les « premiers » gardent l'horodatage Unix du
 * premier passage, à minimiser aussi.
 */
enum ProgressionRecordCategory: string
{
    case TotalXp = 'total_xp';
    case Rank1To2 = 'rank_1_to_2';
    case Rank2To3 = 'rank_2_to_3';
    case Rank3To4 = 'rank_3_to_4';
    case Rank4To5 = 'rank_4_to_5';
    case Rank5ToConstellation1 = 'rank_5_to_constellation_1';
    case Constellation1To2 = 'constellation_1_to_2';
    case Constellation2To3 = 'constellation_2_to_3';
    case Constellation3To4 = 'constellation_3_to_4';
    case Constellation4To5 = 'constellation_4_to_5';
    case FirstRank1To2 = 'first_rank_1_to_2';
    case FirstRank2To3 = 'first_rank_2_to_3';
    case FirstRank3To4 = 'first_rank_3_to_4';
    case FirstRank4To5 = 'first_rank_4_to_5';
    case FirstRank5ToConstellation1 = 'first_rank_5_to_constellation_1';
    case FirstConstellation1To2 = 'first_constellation_1_to_2';
    case FirstConstellation2To3 = 'first_constellation_2_to_3';
    case FirstConstellation3To4 = 'first_constellation_3_to_4';
    case FirstConstellation4To5 = 'first_constellation_4_to_5';

    /** Libellé affiché dans le tableau des hauts-faits. */
    public function label(): string
    {
        return match ($this) {
            self::TotalXp => 'XP totale',
            self::Rank1To2, self::FirstRank1To2 => '1★ → 2★',
            self::Rank2To3, self::FirstRank2To3 => '2★ → 3★',
            self::Rank3To4, self::FirstRank3To4 => '3★ → 4★',
            self::Rank4To5, self::FirstRank4To5 => '4★ → 5★',
            self::Rank5ToConstellation1, self::FirstRank5ToConstellation1 => '5★ → ✪1',
            self::Constellation1To2, self::FirstConstellation1To2 => '✪1 → ✪2',
            self::Constellation2To3, self::FirstConstellation2To3 => '✪2 → ✪3',
            self::Constellation3To4, self::FirstConstellation3To4 => '✪3 → ✪4',
            self::Constellation4To5, self::FirstConstellation4To5 => '✪4 → ✪5',
        };
    }

    /** Nombre de hauts-faits conservés dans la catégorie. */
    public function topSize(): int
    {
        return match (true) {
            self::TotalXp === $this => 5,
            $this->isFirst() => 1,
            default => 3,
        };
    }

    /** Vrai pour le premier joueur à avoir effectué un passage. */
    public function isFirst(): bool
    {
        return str_starts_with($this->value, 'first_');
    }

    /** Vrai quand la plus petite valeur l'emporte : durées et premiers passages. */
    public function lowerWins(): bool
    {
        return self::TotalXp !== $this;
    }

    /**
     * Catégories de durée, dans l'ordre de la progression.
     *
     * @return list<self>
     */
    public static function passageCases(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $category): bool => self::TotalXp !== $category && !$category->isFirst()));
    }

    /** Catégorie du premier joueur à avoir effectué ce passage. */
    public function first(): self
    {
        return self::from('first_'.$this->value);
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
