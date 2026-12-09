<?php

declare(strict_types=1);

namespace App\Tests\Progression;

use App\Entity\CharacterRole;
use App\Entity\DiscordServer;
use App\Entity\GachaUser;
use App\Entity\Rank;
use App\Entity\RoleStat;
use App\Entity\Stat;
use App\Entity\UserStat;
use App\Progression\StatAllocator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class StatAllocatorTest extends TestCase
{
    private const array ARCHIMAGE = ['Éther' => 20, 'Astral' => 60, 'Impact' => 5, 'Aura' => 10, 'Égide' => 5, 'Oracle' => 0];

    private DiscordServer $server;

    /** @var array<int, Rank> */
    private array $ranks = [];

    /** @var array<string, Stat> */
    private array $stats = [];

    /** @var list<RoleStat> */
    private array $roleStats = [];

    /** @var list<UserStat> */
    private array $userStats = [];

    protected function setUp(): void
    {
        $this->server = new DiscordServer('guild-1', 'Guild');
        for ($tier = 1; $tier <= 5; ++$tier) {
            $rank = new Rank($this->server, 'discord-'.$tier, $tier.'★', 1 === $tier ? 100 : 0);
            (new \ReflectionProperty(Rank::class, 'id'))->setValue($rank, $tier);
            $this->ranks[$tier] = $rank;
        }
        foreach (array_keys(self::ARCHIMAGE) as $name) {
            $this->stats[$name] = new Stat($this->server, $name);
        }
        $this->server->updateProgressionSettings([
            'rank_ids' => [1, 2, 3, 4, 5],
            'thresholds' => [100, 100, 100, 100],
            'quarter_percentages' => [20, 40, 60, 80],
            'constellation_threshold' => 100,
            'message_xp' => 7,
            'voice_xp' => 15,
            'voice_interval_minutes' => 5,
            'message_channel_ids' => [],
            'voice_channel_ids' => [],
        ]);
    }

    public function testExpectedPointsFollowTheRarityTable(): void
    {
        self::assertSame(10, StatAllocator::expectedPoints(1, 0, 0));
        self::assertSame(11, StatAllocator::expectedPoints(1, 1, 0));
        self::assertSame(15, StatAllocator::expectedPoints(1, 4, 0));
        self::assertSame(130, StatAllocator::expectedPoints(2, 4, 0));
        self::assertSame(270, StatAllocator::expectedPoints(3, 4, 0));
        self::assertSame(600, StatAllocator::expectedPoints(4, 4, 0));
        self::assertSame(1000, StatAllocator::expectedPoints(5, 0, 0));
        self::assertSame(1222, StatAllocator::expectedPoints(5, 0, 2));

        // Gains annoncés lors du passage à la rareté suivante : +85, +70, +130, +400.
        foreach ([2 => 85, 3 => 70, 4 => 130, 5 => 400] as $tier => $gain) {
            self::assertSame(StatAllocator::expectedPoints($tier, 0, 0), StatAllocator::expectedPoints($tier - 1, 4, 0) + $gain);
        }
    }

    #[DataProvider('seeds')]
    public function testPointsStayWithinTenPercentOfTheRoleTargets(int $seed): void
    {
        $user = $this->user(self::ARCHIMAGE, 5);
        $allocator = $this->allocator($seed);

        self::assertSame(1000, $allocator->allocate($user));

        $values = $this->values();
        self::assertSame(1000, array_sum($values));
        self::assertSame(0, $values['Oracle']);
        foreach (self::ARCHIMAGE as $name => $target) {
            $share = $values[$name] * 100 / 1000;
            self::assertEqualsWithDelta($target, $share, StatAllocator::TOLERANCE, $name);
        }

        self::assertSame(0, $allocator->allocate($user), 'Une fiche déjà complète ne reçoit aucun point.');
        self::assertSame($values, $this->values());
    }

    #[DataProvider('seeds')]
    public function testEachUpKeepsTheDistributionWithinTolerance(int $seed): void
    {
        $user = $this->user(self::ARCHIMAGE, 1);
        $allocator = $this->allocator($seed);
        $allocator->allocate($user);

        for ($gain = 0; $gain < 30; ++$gain) {
            $user->addProgressionXp(20);
            if ($user->progressionXp() >= 100 && $user->rank() !== $this->ranks[5]) {
                $user->advanceProgression(100, $this->ranks[array_search($user->rank(), $this->ranks, true) + 1]);
            } elseif ($user->progressionXp() >= 100) {
                $user->addConstellation(100);
            }
            $allocator->allocate($user);

            $values = $this->values();
            $total = array_sum($values);
            foreach (self::ARCHIMAGE as $name => $target) {
                if ($total >= 100) {
                    self::assertEqualsWithDelta($target, $values[$name] * 100 / $total, StatAllocator::TOLERANCE, $name.' à '.$total.' points');
                }
            }
        }

        self::assertSame(StatAllocator::expectedPoints(5, 0, $user->constellations()), array_sum($this->values()));
    }

    public function testStatsAboveTheirTargetAreNotFedFurther(): void
    {
        $user = $this->user(self::ARCHIMAGE, 3);
        $this->userStats[] = new UserStat($user, $this->stats['Éther'], 100);

        self::assertSame(100, $this->allocator(7)->allocate($user));

        $values = $this->values();
        self::assertSame(100, $values['Éther']);
        self::assertSame(200, array_sum($values));
        self::assertGreaterThan($values['Aura'], $values['Astral']);
    }

    public function testUsersOutsideTheProgressionReceiveNothing(): void
    {
        $staffRank = new Rank($this->server, 'staff', 'Staff', 0, staff: true);
        (new \ReflectionProperty(Rank::class, 'id'))->setValue($staffRank, 99);
        $user = $this->user(self::ARCHIMAGE, 1);
        $user->updateRank($staffRank);

        self::assertSame(0, $this->allocator(1)->allocate($user));
        self::assertSame([], $this->userStats);
    }

    /** @return iterable<array{int}> */
    public static function seeds(): iterable
    {
        foreach ([1, 2, 3, 42, 1337] as $seed) {
            yield 'seed '.$seed => [$seed];
        }
    }

    /** @param array<string, int> $percentages */
    private function user(array $percentages, int $tier): GachaUser
    {
        $role = new CharacterRole($this->server, 'Archimage Céleste', 100);
        foreach ($percentages as $name => $percentage) {
            $this->roleStats[] = new RoleStat($role, $this->stats[$name], $percentage);
        }

        return new GachaUser($this->server, 'user-1', $this->ranks[$tier], $role);
    }

    /** @return array<string, int> */
    private function values(): array
    {
        $values = array_fill_keys(array_keys($this->stats), 0);
        foreach ($this->userStats as $userStat) {
            $values[$userStat->stat()->name()] = $userStat->value();
        }

        return $values;
    }

    private function allocator(int $seed): StatAllocator
    {
        $userStatRepository = self::createStub(EntityRepository::class);
        $userStatRepository->method('findBy')->willReturnCallback(fn (): array => $this->userStats);
        $roleStatRepository = self::createStub(EntityRepository::class);
        $roleStatRepository->method('findBy')->willReturnCallback(fn (array $criteria): array => array_values(array_filter(
            $this->roleStats,
            static fn (RoleStat $roleStat): bool => $roleStat->role() === $criteria['role'],
        )));
        $manager = self::createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturnCallback(static fn (string $class): EntityRepository => UserStat::class === $class ? $userStatRepository : $roleStatRepository);
        $manager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof UserStat) {
                $this->userStats[] = $entity;
            }
        });

        return new StatAllocator($manager, new Randomizer(new Mt19937($seed)));
    }
}
