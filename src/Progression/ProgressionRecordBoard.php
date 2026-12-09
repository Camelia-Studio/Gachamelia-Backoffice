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
            $byCategory[$category] = $records;
        }

        return $byCategory;
    }

    /**
     * Tableau prêt à afficher : XP d'un côté, passages de palier de l'autre.
     *
     * @return array{experience: list<array<string, mixed>>, passages: list<array<string, mixed>>, empty: bool}
     */
    public function view(DiscordServer $server, ?string $viewerDiscordId): array
    {
        $view = ['experience' => [], 'passages' => [], 'empty' => true];
        foreach ($this->records($server) as $category => $records) {
            $category = ProgressionRecordCategory::from($category);
            $entries = [];
            foreach ($records as $index => $record) {
                $entries[] = [
                    'position' => $index + 1,
                    'player_name' => $record->playerName(),
                    'value' => $category->fastest() ? self::duration($record->value()) : number_format($record->value(), 0, ',', ' ').' XP',
                    'achieved_at' => ProgressionRecordKeeper::localTime($record->achievedAt()),
                    'is_viewer' => null !== $viewerDiscordId && $record->userDiscordId() === $viewerDiscordId,
                ];
            }
            $view['empty'] = $view['empty'] && [] === $entries;
            $view[$category->fastest() ? 'passages' : 'experience'][] = [
                'key' => $category->value,
                'label' => $category->label(),
                'entries' => $entries,
            ];
        }

        return $view;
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
