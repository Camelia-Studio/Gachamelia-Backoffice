<?php

declare(strict_types=1);

namespace App\Progression;

use App\Entity\DailyXp;
use App\Entity\DiscordServer;
use App\Entity\GachaUser;
use App\Entity\ProgressionEvent;
use App\Entity\ProgressionRecord;
use App\Enum\ProgressionEventType;
use App\Enum\ProgressionRecordCategory;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tient à jour le tableau des hauts-faits (#39) : top 5 par catégorie et par serveur,
 * une ligne au plus par joueur, recalculée depuis les totaux et le journal de progression.
 */
final readonly class ProgressionRecordKeeper
{
    /** Jours écoulés depuis le premier gain avant qu'une moyenne journalière compte. */
    public const int DAILY_AVERAGE_MIN_DAYS = 7;

    /** Fuseau du journal de progression, comme ProgressionService. */
    public const string TIMEZONE = 'Europe/Paris';

    /** Événements du journal utiles au calcul des passages de palier. */
    private const array PASSAGE_EVENT_TYPES = [
        ProgressionEventType::Rank,
        ProgressionEventType::Constellation,
        ProgressionEventType::StaffShortcut,
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Soumet les valeurs actuelles du joueur. À appeler dans une transaction, après le flush
     * du gain d'XP, pour que le journal du jour soit lisible.
     *
     * @param bool $passages recalculer aussi les passages de palier (après un changement de rang ou une constellation)
     */
    public function record(GachaUser $user, ?string $playerName = null, bool $passages = false): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));
        $candidates = $this->totalCandidate($user, $now);
        $average = $this->currentDailyAverage($user, $now);
        if (null !== $average) {
            $candidates[ProgressionRecordCategory::DailyAverageXp->value] = $average;
        }
        if ($passages) {
            $candidates += self::passages($this->events($user), $user->createdAt());
        }

        $this->apply($user->server(), [[$user, $playerName, $candidates]]);
    }

    /**
     * Recalcule le tableau du serveur depuis les totaux et tout le journal, en fusionnant avec l'existant :
     * un haut-fait n'est jamais dégradé et les pseudos connus sont gardés. Relancer ne change donc rien.
     * À appeler dans une transaction.
     */
    public function rebuild(DiscordServer $server): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));
        $days = [];
        foreach ($this->entityManager->getRepository(DailyXp::class)->findBy(['server' => $server], ['day' => 'ASC']) as $daily) {
            $days[spl_object_id($daily->user())][] = ['day' => $daily->day(), 'xp' => $daily->messageXp() + $daily->voiceXp()];
        }
        $events = [];
        foreach ($this->entityManager->getRepository(ProgressionEvent::class)->findBy(
            ['server' => $server, 'type' => self::PASSAGE_EVENT_TYPES],
            ['id' => 'ASC'],
        ) as $event) {
            $events[spl_object_id($event->user())][] = $event;
        }

        $entries = [];
        foreach ($this->entityManager->getRepository(GachaUser::class)->findBy(['server' => $server], ['id' => 'ASC']) as $user) {
            $candidates = $this->totalCandidate($user, $now);
            $average = self::bestDailyAverage($days[spl_object_id($user)] ?? []);
            if (null !== $average) {
                $candidates[ProgressionRecordCategory::DailyAverageXp->value] = $average;
            }
            $candidates += self::passages($events[spl_object_id($user)] ?? [], $user->createdAt());
            $entries[] = [$user, null, $candidates];
        }

        $this->apply($server, $entries);
    }

    /**
     * @param list<array{GachaUser, ?string, array<string, array{int, \DateTimeImmutable}>}> $entries joueur, pseudo et valeurs à soumettre
     */
    private function apply(DiscordServer $server, array $entries): void
    {
        // Une seule mise à jour à la fois par serveur : le top 5 est partagé entre ses joueurs.
        $this->entityManager->lock($server, LockMode::PESSIMISTIC_WRITE);
        $byCategory = [];
        $knownNames = [];
        foreach ($this->entityManager->getRepository(ProgressionRecord::class)->findBy(['server' => $server]) as $record) {
            $byCategory[$record->category()->value][] = $record;
            if (null !== $record->playerName()) {
                $knownNames[$record->userDiscordId()] = $record->playerName();
            }
        }

        foreach ($entries as [$user, $playerName, $candidates]) {
            foreach ($byCategory as $records) {
                foreach ($records as $record) {
                    if ($record->userDiscordId() === $user->discordId()) {
                        $record->refreshPlayer($user, $playerName);
                    }
                }
            }
            // Pseudo déjà connu par un autre haut-fait, pour les gains envoyés sans pseudo.
            $playerName ??= $knownNames[$user->discordId()] ?? null;
            foreach ($candidates as $category => [$value, $achievedAt]) {
                $change = self::submit($byCategory[$category] ?? [], $user, ProgressionRecordCategory::from($category), $value, $achievedAt, $playerName);
                if ($change['added'] instanceof ProgressionRecord) {
                    $this->entityManager->persist($change['added']);
                    $byCategory[$category][] = $change['added'];
                }
                foreach ($change['removed'] as $removed) {
                    $this->entityManager->remove($removed);
                    $byCategory[$category] = array_values(array_filter($byCategory[$category], static fn (ProgressionRecord $record): bool => $record !== $removed));
                }
            }
        }
    }

    /** @return array<string, array{int, \DateTimeImmutable}> */
    private function totalCandidate(GachaUser $user, \DateTimeImmutable $now): array
    {
        return $user->totalXp() > 0 ? [ProgressionRecordCategory::TotalXp->value => [$user->totalXp(), $now]] : [];
    }

    /**
     * @param list<ProgressionRecord> $records top actuel de la catégorie
     *
     * @return array{added: ?ProgressionRecord, removed: list<ProgressionRecord>}
     */
    public static function submit(array $records, GachaUser $user, ProgressionRecordCategory $category, int $value, \DateTimeImmutable $achievedAt, ?string $playerName = null): array
    {
        foreach ($records as $record) {
            if ($record->userDiscordId() === $user->discordId()) {
                $record->improve($value, $achievedAt);

                return ['added' => null, 'removed' => []];
            }
        }

        $candidate = new ProgressionRecord($user, $category, $value, $achievedAt, $playerName);
        $ranked = [...$records, $candidate];
        usort($ranked, ProgressionRecord::compare(...));
        $removed = \array_slice($ranked, ProgressionRecordCategory::TOP_SIZE);
        if (\in_array($candidate, $removed, true)) {
            return ['added' => null, 'removed' => []];
        }

        return ['added' => $candidate, 'removed' => $removed];
    }

    /**
     * Meilleure durée de chaque passage de palier, en secondes, avec la date d'arrivée.
     * Le 1★ part de la création de la fiche ; un passage dont le départ n'est pas journalisé est ignoré.
     *
     * @param list<ProgressionEvent> $events journal du joueur, dans l'ordre d'enregistrement
     *
     * @return array<string, array{int, \DateTimeImmutable}>
     */
    public static function passages(array $events, \DateTimeImmutable $createdAt): array
    {
        // La fiche est datée à l'instant réel ; le journal, à l'heure de Paris.
        $reachedAt = ['rank:1' => $createdAt->setTimezone(new \DateTimeZone(self::TIMEZONE))];
        $best = [];
        foreach ($events as $event) {
            $occurredAt = self::localTime($event->occurredAt());
            [$reached, $start, $category] = match ($event->type()) {
                ProgressionEventType::Rank => [
                    'rank:'.$event->newValue(),
                    'rank:'.($event->newValue() - 1),
                    ProgressionRecordCategory::rankPassage($event->newValue()),
                ],
                ProgressionEventType::Constellation => [
                    'constellation:'.$event->newValue(),
                    1 === $event->newValue() ? 'rank:5' : 'constellation:'.($event->newValue() - 1),
                    ProgressionRecordCategory::constellationPassage($event->newValue()),
                ],
                // Le raccourci du staff fixe le départ du palier suivant sans compter comme un passage.
                ProgressionEventType::StaffShortcut => ['rank:'.$event->newValue(), null, null],
                ProgressionEventType::Quarter => [null, null, null],
            };
            if (null === $reached) {
                continue;
            }
            if ($category instanceof ProgressionRecordCategory && isset($reachedAt[$start])) {
                $seconds = max(0, $occurredAt->getTimestamp() - $reachedAt[$start]->getTimestamp());
                if (!isset($best[$category->value]) || $seconds < $best[$category->value][0]) {
                    $best[$category->value] = [$seconds, $occurredAt];
                }
            }
            $reachedAt[$reached] = $occurredAt;
        }

        return $best;
    }

    /**
     * Le journal et les hauts-faits stockent l'heure de Paris sans fuseau : une date relue depuis la base
     * porte le fuseau par défaut de PHP. On réinterprète donc l'heure affichée comme heure de Paris.
     */
    public static function localTime(\DateTimeImmutable $wallClock): \DateTimeImmutable
    {
        return new \DateTimeImmutable($wallClock->format('Y-m-d H:i:s'), new \DateTimeZone(self::TIMEZONE));
    }

    /**
     * Moyenne journalière entière : XP cumulée ÷ jours écoulés depuis le premier jour de gain inclus.
     * Null tant que moins de DAILY_AVERAGE_MIN_DAYS jours se sont écoulés.
     */
    public static function dailyAverage(int $xp, \DateTimeImmutable $firstDay, \DateTimeImmutable $day): ?int
    {
        $days = (int) $firstDay->setTime(0, 0)->diff($day->setTime(0, 0))->days + 1;

        return $xp > 0 && $days >= self::DAILY_AVERAGE_MIN_DAYS ? intdiv($xp, $days) : null;
    }

    /**
     * Meilleur pic de moyenne journalière sur tout le journal : la moyenne n'augmente qu'un jour de gain.
     *
     * @param list<array{day: \DateTimeImmutable, xp: int}> $days journal du joueur, par jour croissant
     *
     * @return array{int, \DateTimeImmutable}|null
     */
    public static function bestDailyAverage(array $days): ?array
    {
        $best = null;
        $cumulated = 0;
        foreach ($days as $row) {
            $cumulated += $row['xp'];
            $average = self::dailyAverage($cumulated, $days[0]['day'], $row['day']);
            if (null !== $average && (null === $best || $average > $best[0])) {
                $best = [$average, $row['day']];
            }
        }

        return $best;
    }

    /** @return array{int, \DateTimeImmutable}|null */
    private function currentDailyAverage(GachaUser $user, \DateTimeImmutable $now): ?array
    {
        $row = $this->entityManager->createQueryBuilder()
            ->select('SUM(daily.messageXp + daily.voiceXp) AS xp', 'MIN(daily.day) AS first_day')
            ->from(DailyXp::class, 'daily')
            ->where('daily.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleResult();
        if (!\is_array($row) || null === $row['first_day']) {
            return null;
        }
        $firstDay = new \DateTimeImmutable((string) $row['first_day'], $now->getTimezone());
        $average = self::dailyAverage((int) $row['xp'], $firstDay, $now);

        return null === $average ? null : [$average, $now];
    }

    /** @return list<ProgressionEvent> */
    private function events(GachaUser $user): array
    {
        return array_values($this->entityManager->getRepository(ProgressionEvent::class)->findBy(
            ['user' => $user, 'type' => self::PASSAGE_EVENT_TYPES],
            ['id' => 'ASC'],
        ));
    }
}
