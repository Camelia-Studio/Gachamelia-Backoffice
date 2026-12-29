<?php

declare(strict_types=1);

namespace App\Progression;

use App\Entity\DiscordServer;
use App\Entity\ProgressionRecord;
use App\Enum\ProgressionRecordCategory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lecture du tableau des hauts-faits d'un serveur, pour l'API du bot et la page du backoffice.
 */
final readonly class ProgressionRecordBoard
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Hauts-faits classés de chaque catégorie, dans l'ordre de l'enum, catégories vides comprises.
     *
     * @return array<string, list<ProgressionRecord>>
     */
    public function records(DiscordServer $server): array
    {
        $byCategory = array_fill_keys(array_map(static fn (ProgressionRecordCategory $category): string => $category->value, ProgressionRecordCategory::cases()), []);
        foreach ($this->entityManager->getRepository(ProgressionRecord::class)->findBy(['server' => $server]) as $record) {
            $byCategory[$record->category()->value][] = $record;
        }
        foreach ($byCategory as $category => $records) {
            usort($records, ProgressionRecord::compare(...));
            // Des lignes au-delà du classement peuvent rester tant qu'aucun nouveau joueur n'y entre.
            $byCategory[$category] = \array_slice($records, 0, ProgressionRecordCategory::from($category)->topSize());
        }

        return $byCategory;
    }

    /**
     * Tableau prêt à afficher : XP totale d'un côté, passages de palier de l'autre.
     *
     * @return array{experience: list<array<string, mixed>>, passages: list<array<string, mixed>>, empty: bool}
     */
    public function view(DiscordServer $server, ?string $viewerDiscordId): array
    {
        $records = $this->records($server);
        $total = ProgressionRecordCategory::TotalXp;
        $view = [
            'experience' => [[
                'key' => $total->value,
                'label' => $total->label(),
                'entries' => $this->entries($records[$total->value], $viewerDiscordId),
            ]],
            'passages' => [],
            'empty' => [] === array_filter($records),
        ];
        foreach (ProgressionRecordCategory::passageCases() as $category) {
            $view['passages'][] = [
                'key' => $category->value,
                'label' => $category->label(),
                'first' => $this->entries($records[$category->first()->value], $viewerDiscordId)[0] ?? null,
                'entries' => $this->entries($records[$category->value], $viewerDiscordId),
            ];
        }

        return $view;
    }

    /**
     * @param list<ProgressionRecord> $records
     *
     * @return list<array<string, mixed>>
     */
    private function entries(array $records, ?string $viewerDiscordId): array
    {
        return array_map(static fn (ProgressionRecord $record, int $index): array => [
            'position' => $index + 1,
            'player_name' => $record->playerName(),
            'value' => match (true) {
                ProgressionRecordCategory::TotalXp === $record->category() => number_format($record->value(), 0, ',', ' ').' XP',
                $record->category()->isFirst() => null,
                default => self::duration($record->value()),
            },
            'achieved_at' => ProgressionRecordKeeper::localTime($record->achievedAt()),
            'is_viewer' => null !== $viewerDiscordId && $record->userDiscordId() === $viewerDiscordId,
        ], $records, array_keys($records));
    }

    /** Durée lisible, sur les deux unités les plus grandes : « 3 j 4 h », « 2 h 15 min », « 40 s ». */
    public static function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return match (true) {
            $days > 0 => $days.' j'.($hours > 0 ? ' '.$hours.' h' : ''),
            $hours > 0 => $hours.' h'.($minutes > 0 ? ' '.$minutes.' min' : ''),
            $minutes > 0 => $minutes.' min',
            default => max(0, $seconds).' s',
        };
    }
}
