<?php

declare(strict_types=1);

namespace App\Progression;

use App\Entity\CharacterRole;
use App\Entity\GachaUser;
use App\Entity\Rank;
use App\Entity\RoleStat;
use App\Entity\Stat;
use App\Entity\UserStat;
use Doctrine\ORM\EntityManagerInterface;
use Random\Randomizer;

/**
 * Répartit les points de statistiques de base d'une fiche selon sa rareté (#23)
 * et les proportions de son rôle (#24).
 */
final readonly class StatAllocator
{
    /** Points totaux à l'obtention de chaque rareté, de 1★ à 5★. */
    public const array RANK_POINTS = [10, 100, 200, 400, 1000];

    /** Points gagnés à chaque quart de palier, de 1★ à 4★. */
    public const array QUARTER_POINTS = [
        [1, 1, 1, 2],
        [5, 10, 5, 10],
        [10, 15, 20, 25],
        [25, 50, 25, 100],
    ];

    public const int CONSTELLATION_POINTS = 111;

    /** Écart toléré, en points de pourcentage, entre la part d'une stat et la cible de son rôle. */
    public const int TOLERANCE = 10;

    private Randomizer $randomizer;

    public function __construct(
        private EntityManagerInterface $entityManager,
        ?Randomizer $randomizer = null,
    ) {
        $this->randomizer = $randomizer ?? new Randomizer();
    }

    /**
     * Points totaux attendus pour une rareté (1 à 5), un quart de palier atteint (0 à 4) et un nombre de constellations.
     */
    public static function expectedPoints(int $tier, int $quarter, int $constellations): int
    {
        if ($tier < 1 || $tier > 5) {
            throw new \InvalidArgumentException('invalid_tier');
        }

        $points = self::RANK_POINTS[$tier - 1];
        if ($tier < 5) {
            $points += array_sum(\array_slice(self::QUARTER_POINTS[$tier - 1], 0, max(0, min(4, $quarter))));
        } else {
            $points += self::CONSTELLATION_POINTS * max(0, $constellations);
        }

        return $points;
    }

    /**
     * Complète les stats de base jusqu'au total attendu pour la progression de la fiche.
     * La fiche doit déjà être persistée. Retourne le nombre de points distribués.
     */
    public function allocate(GachaUser $user): int
    {
        $expected = $this->expectedPointsFor($user);
        $role = $user->role();
        if (null === $expected || !$role instanceof CharacterRole) {
            return 0;
        }

        $targets = $this->roleTargets($role);
        if ([] === $targets) {
            return 0;
        }

        /** @var array<int, UserStat> $userStats */
        $userStats = [];
        $total = 0;
        foreach ($this->entityManager->getRepository(UserStat::class)->findBy(['user' => $user]) as $userStat) {
            if (!$userStat instanceof UserStat) {
                continue;
            }
            $userStats[spl_object_id($userStat->stat())] = $userStat;
            $total += max(0, $userStat->value());
        }

        $missing = $expected - $total;
        if ($missing <= 0) {
            return 0;
        }

        $values = [];
        foreach (array_keys($targets) as $key) {
            $values[$key] = max(0, ($userStats[$key] ?? null)?->value() ?? 0);
        }
        $percentages = array_map(static fn (array $target): int => $target[1], $targets);

        for ($point = 0; $point < $missing; ++$point) {
            ++$values[$this->pick($percentages, $values, $total)];
            ++$total;
        }

        foreach ($targets as $key => [$stat]) {
            $userStat = $userStats[$key] ?? null;
            if ($userStat instanceof UserStat) {
                if ($userStat->value() !== $values[$key]) {
                    $userStat->updateValue($values[$key]);
                }
            } elseif ($values[$key] > 0) {
                $this->entityManager->persist(new UserStat($user, $stat, $values[$key]));
            }
        }

        return $missing;
    }

    /**
     * Choisit la stat qui reçoit le prochain point : d'abord celles sous leur cible de plus de la tolérance,
     * sinon celles qui ne la dépassent pas de plus de la tolérance, au hasard pondéré par la cible.
     *
     * @param array<int, int> $percentages
     * @param array<int, int> $values
     */
    private function pick(array $percentages, array $values, int $total): int
    {
        $under = [];
        $allowed = [];
        foreach ($percentages as $key => $percentage) {
            $share = 0 === $total ? 0.0 : $values[$key] * 100 / $total;
            if ($share < $percentage - self::TOLERANCE) {
                $under[$key] = $percentage;
            } elseif ($share <= $percentage + self::TOLERANCE) {
                $allowed[$key] = $percentage;
            }
        }

        $candidates = [] !== $under ? $under : ([] !== $allowed ? $allowed : $percentages);
        $point = $this->randomizer->getInt(1, array_sum($candidates));
        foreach ($candidates as $key => $weight) {
            $point -= $weight;
            if ($point <= 0) {
                return $key;
            }
        }

        return array_key_last($candidates);
    }

    private function expectedPointsFor(GachaUser $user): ?int
    {
        $rank = $user->rank();
        $settings = ProgressionSettings::validate($user->server()->progressionSettings());
        if (!$rank instanceof Rank || null === $settings || null === $rank->id()) {
            return null;
        }

        $index = array_search($rank->id(), $settings['rank_ids'], true);
        if (false === $index) {
            return null;
        }

        $quarter = ProgressionService::quarter($user->progressionXp(), $index, $settings);

        return self::expectedPoints($index + 1, $quarter, $user->constellations());
    }

    /**
     * @return array<int, array{0: Stat, 1: int}> cibles du rôle indexées par stat, hors stats à 0 %
     */
    private function roleTargets(CharacterRole $role): array
    {
        $targets = [];
        foreach ($this->entityManager->getRepository(RoleStat::class)->findBy(['role' => $role]) as $roleStat) {
            if ($roleStat instanceof RoleStat && $roleStat->percentage() > 0) {
                $targets[spl_object_id($roleStat->stat())] = [$roleStat->stat(), $roleStat->percentage()];
            }
        }

        return $targets;
    }
}
