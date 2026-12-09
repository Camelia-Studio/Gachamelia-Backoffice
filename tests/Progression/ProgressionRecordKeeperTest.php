<?php

declare(strict_types=1);

namespace App\Tests\Progression;

use App\Entity\DiscordServer;
use App\Entity\GachaUser;
use App\Entity\ProgressionEvent;
use App\Entity\ProgressionRecord;
use App\Entity\Rank;
use App\Enum\ProgressionEventType;
use App\Enum\ProgressionRecordCategory;
use App\Progression\ProgressionRecordKeeper;
use PHPUnit\Framework\TestCase;

final class ProgressionRecordKeeperTest extends TestCase
{
    public function testTopKeepsFiveBestPlayersOncePerCategory(): void
    {
        $server = new DiscordServer('guild-1', 'Guild');
        $at = new \DateTimeImmutable('2026-12-01 10:00:00');
        $records = [];
        foreach ([300, 100, 500, 200, 400] as $index => $value) {
            $change = ProgressionRecordKeeper::submit($records, new GachaUser($server, 'user-'.$index), ProgressionRecordCategory::TotalXp, $value, $at, 'Joueur '.$index);
            self::assertInstanceOf(ProgressionRecord::class, $change['added']);
            self::assertSame([], $change['removed']);
            $records[] = $change['added'];
        }

        // Une valeur égale à la 5e place arrive après : elle ne remplace pas le détenteur plus ancien.
        $late = ProgressionRecordKeeper::submit($records, new GachaUser($server, 'user-late'), ProgressionRecordCategory::TotalXp, 100, $at->modify('+1 day'));
        self::assertNull($late['added']);

        $better = ProgressionRecordKeeper::submit($records, new GachaUser($server, 'user-new'), ProgressionRecordCategory::TotalXp, 250, $at->modify('+1 day'), 'Nouveau');
        self::assertSame(250, $better['added']?->value());
        self::assertSame('Nouveau', $better['added']->playerName());
        self::assertSame([$records[1]], $better['removed']);

        // Un joueur déjà classé améliore sa ligne au lieu d'en créer une deuxième.
        $existing = new GachaUser($server, 'user-0');
        $improved = ProgressionRecordKeeper::submit($records, $existing, ProgressionRecordCategory::TotalXp, 350, $at->modify('+2 days'));
        self::assertSame(['added' => null, 'removed' => []], $improved);
        self::assertSame(350, $records[0]->value());
        self::assertSame('2026-12-03 10:00:00', $records[0]->achievedAt()->format('Y-m-d H:i:s'));
        ProgressionRecordKeeper::submit($records, $existing, ProgressionRecordCategory::TotalXp, 10, $at->modify('+3 days'));
        self::assertSame(350, $records[0]->value());
    }

    public function testFastestPassagesKeepTheShortestDurations(): void
    {
        $server = new DiscordServer('guild-1', 'Guild');
        $at = new \DateTimeImmutable('2026-12-01 10:00:00');
        $user = new GachaUser($server, 'user-1');
        $slow = ProgressionRecordKeeper::submit([], $user, ProgressionRecordCategory::Rank1To2, 3600, $at)['added'];
        self::assertInstanceOf(ProgressionRecord::class, $slow);

        $fast = ProgressionRecordKeeper::submit([$slow], new GachaUser($server, 'user-2'), ProgressionRecordCategory::Rank1To2, 60, $at)['added'];
        self::assertInstanceOf(ProgressionRecord::class, $fast);
        self::assertSame(-1, ProgressionRecord::compare($fast, $slow));
        self::assertFalse($slow->improve(7200, $at));
        self::assertTrue($slow->improve(30, $at));
    }

    public function testPassagesAreMeasuredFromTheJournal(): void
    {
        $server = new DiscordServer('guild-1', 'Guild');
        $rank = new Rank($server, 'discord-1', '1★', 100);
        $user = new GachaUser($server, 'user-1', $rank);
        // Fiche créée à 23 h UTC, soit minuit à Paris ; le journal relu depuis la base porte le fuseau UTC.
        $createdAt = new \DateTimeImmutable('2026-11-30 23:00:00', new \DateTimeZone('UTC'));
        $event = static fn (ProgressionEventType $type, int $previous, int $new, string $at): ProgressionEvent => new ProgressionEvent($user, $type, 1, $rank, $previous, $new, new \DateTimeImmutable($at, new \DateTimeZone('UTC')));

        $passages = ProgressionRecordKeeper::passages([
            $event(ProgressionEventType::Rank, 1, 2, '2026-12-01 01:00:00'),
            $event(ProgressionEventType::Rank, 2, 3, '2026-12-01 03:00:00'),
            $event(ProgressionEventType::Rank, 3, 4, '2026-12-02 03:00:00'),
            $event(ProgressionEventType::Rank, 4, 5, '2026-12-02 04:00:00'),
            $event(ProgressionEventType::Constellation, 0, 1, '2026-12-02 04:00:00'),
            $event(ProgressionEventType::Constellation, 1, 2, '2026-12-02 05:30:00'),
            // Remise au rang 3 puis nouvelle montée plus rapide : la meilleure durée est gardée.
            $event(ProgressionEventType::Rank, 2, 3, '2026-12-03 00:00:00'),
            $event(ProgressionEventType::Rank, 3, 4, '2026-12-03 00:10:00'),
        ], $createdAt);

        self::assertSame([
            'rank_1_to_2' => 3600,
            'rank_2_to_3' => 7200,
            'rank_3_to_4' => 600,
            'rank_4_to_5' => 3600,
            'rank_5_to_constellation_1' => 0,
            'constellation_1_to_2' => 5400,
        ], array_map(static fn (array $passage): int => $passage[0], $passages));
        self::assertSame('2026-12-03T00:10:00+01:00', $passages['rank_3_to_4'][1]->format(\DateTimeInterface::ATOM));

        // Le raccourci du staff ne compte pas comme passage, mais fixe le départ du palier suivant.
        self::assertSame(['rank_3_to_4' => 3600], array_map(static fn (array $passage): int => $passage[0], ProgressionRecordKeeper::passages([
            $event(ProgressionEventType::StaffShortcut, 1, 3, '2026-12-01 01:00:00'),
            $event(ProgressionEventType::Rank, 3, 4, '2026-12-01 02:00:00'),
        ], $createdAt)));

        // Sans départ journalisé (rang posé à la main), le passage est ignoré.
        self::assertSame([], ProgressionRecordKeeper::passages([$event(ProgressionEventType::Rank, 3, 4, '2026-12-02 03:00:00')], $createdAt));
    }

    public function testDailyAverageNeedsSevenDaysAndKeepsThePeak(): void
    {
        $day = static fn (string $date): \DateTimeImmutable => new \DateTimeImmutable($date);
        self::assertNull(ProgressionRecordKeeper::dailyAverage(600, $day('2026-12-01'), $day('2026-12-06 23:00:00')));
        self::assertSame(100, ProgressionRecordKeeper::dailyAverage(700, $day('2026-12-01'), $day('2026-12-07 08:00:00')));
        self::assertNull(ProgressionRecordKeeper::dailyAverage(0, $day('2026-12-01'), $day('2026-12-20')));

        self::assertNull(ProgressionRecordKeeper::bestDailyAverage([]));
        $best = ProgressionRecordKeeper::bestDailyAverage([
            ['day' => $day('2026-12-01'), 'xp' => 1000],
            ['day' => $day('2026-12-07'), 'xp' => 400],
            ['day' => $day('2026-12-08'), 'xp' => 200],
            ['day' => $day('2026-12-20'), 'xp' => 300],
        ]);
        self::assertSame([200, '2026-12-07'], [$best[0] ?? null, ($best[1] ?? null)?->format('Y-m-d')]);
    }
}
