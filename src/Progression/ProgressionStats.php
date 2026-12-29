<?php

declare(strict_types=1);

namespace App\Progression;

use App\Entity\ChannelXp;
use App\Entity\DailyXp;
use App\Entity\DiscordServer;
use App\Entity\GachaUser;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Statistiques globales d'un serveur affichées avec les hauts-faits : moyennes d'XP, membres actifs
 * (au moins 1 XP gagnée) et salons qui ont distribué le plus d'XP.
 */
final readonly class ProgressionStats
{
    public const int RECENT_DAYS = 30;
    public const int TOP_CHANNELS = 5;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** Ajoute un gain au cumul du salon, en une seule requête pour supporter les gains simultanés. */
    public function addChannelXp(DiscordServer $server, string $channelId, int $xp): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO channel_xp (server_id, channel_id, xp) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE xp = xp + ?',
            [$server->id(), $channelId, $xp, $xp],
        );
    }

    /**
     * @return array{
     *     active_members: array{recent: int, all_time: int},
     *     member_daily_xp: array{recent: int, all_time: int},
     *     server_daily_xp: array{recent: int, all_time: int},
     *     channels: list<array{channel_id: string, xp: int}>
     * }
     */
    public function summary(DiscordServer $server): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone(ProgressionRecordKeeper::TIMEZONE));
        $recent = $this->journal($server, $today->modify('-'.(self::RECENT_DAYS - 1).' days'));
        $allTime = $this->journal($server, null);
        // Jours couverts par le journal : un serveur suivi depuis dix jours n'est pas divisé par trente.
        $days = null === $allTime['first_day']
            ? 0
            : (int) (new \DateTimeImmutable($allTime['first_day'], $today->getTimezone()))->diff($today)->days + 1;

        return [
            'active_members' => [
                'recent' => $recent['members'],
                // Les totaux comptent aussi l'XP gagnée avant le journal journalier.
                'all_time' => (int) $this->entityManager->createQuery(
                    'SELECT COUNT(player.id) FROM '.GachaUser::class.' player WHERE player.server = :server AND player.totalXp > 0',
                )->setParameter('server', $server)->getSingleScalarResult(),
            ],
            'member_daily_xp' => [
                'recent' => $this->average($recent['xp'], $recent['member_days']),
                'all_time' => $this->average($allTime['xp'], $allTime['member_days']),
            ],
            'server_daily_xp' => [
                'recent' => $this->average($recent['xp'], min($days, self::RECENT_DAYS)),
                'all_time' => $this->average($allTime['xp'], $days),
            ],
            'channels' => array_map(
                static fn (ChannelXp $channel): array => ['channel_id' => $channel->channelId(), 'xp' => $channel->xp()],
                $this->entityManager->getRepository(ChannelXp::class)->findBy(['server' => $server], ['xp' => 'DESC', 'id' => 'ASC'], self::TOP_CHANNELS),
            ),
        ];
    }

    /** @return array{xp: int, member_days: int, members: int, first_day: ?string} */
    private function journal(DiscordServer $server, ?\DateTimeImmutable $since): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('SUM(daily.messageXp + daily.voiceXp) AS xp', 'COUNT(daily.id) AS member_days', 'COUNT(DISTINCT daily.user) AS members', 'MIN(daily.day) AS first_day')
            ->from(DailyXp::class, 'daily')
            ->where('daily.server = :server AND daily.messageXp + daily.voiceXp > 0')
            ->setParameter('server', $server);
        if ($since instanceof \DateTimeImmutable) {
            $query->andWhere('daily.day >= :since')->setParameter('since', $since, 'date_immutable');
        }
        /** @var array{xp: int|string|null, member_days: int|string, members: int|string, first_day: ?string} $row */
        $row = $query->getQuery()->getSingleResult();

        return ['xp' => (int) $row['xp'], 'member_days' => (int) $row['member_days'], 'members' => (int) $row['members'], 'first_day' => $row['first_day']];
    }

    private function average(int $xp, int $count): int
    {
        return $count > 0 ? (int) round($xp / $count) : 0;
    }
}
