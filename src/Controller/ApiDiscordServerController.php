<?php

declare(strict_types=1);

namespace App\Controller;

use App\Backoffice\CatalogValidator;
use App\Entity\ByeMessage;
use App\Entity\CharacterRole;
use App\Entity\DiscordServer;
use App\Entity\Element;
use App\Entity\ProgressionRecord;
use App\Entity\Rank;
use App\Entity\RoleStat;
use App\Entity\Stat;
use App\Entity\WelcomeMessage;
use App\Progression\ProgressionRecordBoard;
use App\Progression\ProgressionRecordKeeper;
use App\Progression\ProgressionStats;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ApiDiscordServerController extends AbstractController
{
    #[Route('/api/discord-servers/{discordId}/catalogue', name: 'api_discord_servers_catalogue', methods: ['GET'])]
    public function catalogue(
        string $discordId,
        Request $request,
        EntityManagerInterface $entityManager,
        CatalogValidator $catalogValidator,
    ): JsonResponse {
        $server = $entityManager->getRepository(DiscordServer::class)->findOneBy(['discordId' => $discordId]);
        if (!$server instanceof DiscordServer) {
            return $this->json(['error' => 'server_not_found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'server' => $this->serverPayload($server),
            'validation' => $catalogValidator->validateServer($server)->toArray(),
            'catalogue' => $this->cataloguePayload($entityManager, $server, $request->query->getBoolean('message_xp_filters')),
        ]);
    }

    #[Route('/api/discord-servers/{discordId}/progression-records', name: 'api_discord_servers_progression_records', methods: ['GET'])]
    public function progressionRecords(string $discordId, EntityManagerInterface $entityManager, ProgressionRecordBoard $board, ProgressionStats $stats): JsonResponse
    {
        $server = $entityManager->getRepository(DiscordServer::class)->findOneBy(['discordId' => $discordId]);
        if (!$server instanceof DiscordServer) {
            return $this->json(['error' => 'server_not_found'], Response::HTTP_NOT_FOUND);
        }

        $records = [];
        foreach ($board->records($server) as $category => $categoryRecords) {
            $records[$category] = array_map(static fn (ProgressionRecord $record, int $index): array => [
                'position' => $index + 1,
                'value' => $record->value(),
                'user_discord_id' => $record->userDiscordId(),
                'player_name' => $record->playerName(),
                'achieved_at' => ProgressionRecordKeeper::localTime($record->achievedAt())->format(\DateTimeInterface::ATOM),
            ], $categoryRecords, array_keys($categoryRecords));
        }

        return $this->json([
            'records' => $records,
            'stats' => $stats->summary($server),
            'public_channel_role_id' => $server->publicChannelRoleId(),
        ]);
    }

    #[Route('/api/discord-servers', name: 'api_discord_servers_upsert', methods: ['POST'])]
    public function upsert(Request $request, EntityManagerInterface $entityManager, ProgressionRecordKeeper $records, LoggerInterface $logger): JsonResponse
    {
        $payload = $this->jsonPayload($request);
        if (null === $payload) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $discordId = $this->requiredString($payload, 'discord_id');
        $name = $this->requiredString($payload, 'name');
        $icon = $this->nullableString($payload, 'icon');
        if (null === $discordId || null === $name) {
            return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
        }

        $repository = $entityManager->getRepository(DiscordServer::class);
        $server = $repository->findOneBy(['discordId' => $discordId]);
        $created = false;

        if (!$server instanceof DiscordServer) {
            $server = new DiscordServer($discordId, $name, $icon);
            $entityManager->persist($server);
            $created = true;
        } else {
            $server->refreshCache($name, $icon);
        }

        $entityManager->flush();

        // Le bot rafraîchit chaque serveur au démarrage : on en profite pour reconstituer les hauts-faits
        // depuis le journal. La fusion est idempotente ; un échec ne doit pas bloquer la synchronisation.
        $payload = ['server' => $this->serverPayload($server)];
        try {
            $entityManager->wrapInTransaction(static function () use ($records, $server): void {
                $records->rebuild($server);
            });
        } catch (\Throwable $exception) {
            $logger->error('Reconstruction des hauts-faits impossible pour le serveur {server}.', ['server' => $server->discordId(), 'exception' => $exception]);
        }

        return $this->json($payload, $created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    #[Route('/api/discord-servers/{discordId}/settings', name: 'api_discord_servers_settings_update', methods: ['PATCH'])]
    public function updateSettings(string $discordId, Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        $payload = $this->jsonPayload($request);
        if (null === $payload) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $server = $entityManager->getRepository(DiscordServer::class)->findOneBy(['discordId' => $discordId]);
        if (!$server instanceof DiscordServer) {
            return $this->json(['error' => 'server_not_found'], Response::HTTP_NOT_FOUND);
        }
        if (!$server->active()) {
            return $this->json(['error' => 'server_inactive'], Response::HTTP_CONFLICT);
        }

        [$validWelcomeChannelId, $welcomeChannelId] = $this->nullablePayloadStringOrCurrent($payload, 'welcome_channel_id', $server->welcomeChannelId());
        [$validByeChannelId, $byeChannelId] = $this->nullablePayloadStringOrCurrent($payload, 'bye_channel_id', $server->byeChannelId());
        [$validStaffRoleId, $staffRoleId] = $this->nullablePayloadStringOrCurrent($payload, 'staff_role_id', $server->staffRoleId());
        if (!$validWelcomeChannelId || !$validByeChannelId || !$validStaffRoleId) {
            return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
        }

        $server->updateSettings($welcomeChannelId, $byeChannelId, $staffRoleId);
        $entityManager->flush();

        return $this->json([
            'server' => $this->serverPayload($server),
        ]);
    }

    #[Route('/api/discord-servers/{discordId}', name: 'api_discord_servers_deactivate', methods: ['DELETE'])]
    public function deactivate(string $discordId, EntityManagerInterface $entityManager): JsonResponse
    {
        $server = $entityManager->getRepository(DiscordServer::class)->findOneBy(['discordId' => $discordId]);
        if ($server instanceof DiscordServer) {
            $server->deactivate();
            $entityManager->flush();
        }

        return $this->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jsonPayload(Request $request): ?array
    {
        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            return null;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requiredString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (!\is_string($value)) {
            return null;
        }

        $value = trim($value);

        return '' !== $value ? $value : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function nullableString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (null === $value) {
            return null;
        }

        if (!\is_string($value)) {
            return null;
        }

        $value = trim($value);

        return '' !== $value ? $value : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    /**
     * @param array<string, mixed> $payload
     *
     * @return array{bool, ?string}
     */
    private function nullablePayloadStringOrCurrent(array $payload, string $key, ?string $current): array
    {
        if (!\array_key_exists($key, $payload)) {
            return [true, $current];
        }

        $value = $payload[$key];
        if (null === $value) {
            return [true, null];
        }
        if (!\is_string($value)) {
            return [false, null];
        }

        $value = trim($value);
        if ('' === $value || \strlen($value) > 32) {
            return [false, null];
        }

        return [true, $value];
    }

    /**
     * @return array{discord_id: string, name: string, icon: ?string, settings: array{welcome_channel_id: ?string, bye_channel_id: ?string, staff_role_id: ?string, quick_leave_filter_enabled: bool, quick_leave_delay_minutes: int}, lifecycle: array{active: bool, last_seen_at: string, inactive_at: ?string}}
     */
    private function serverPayload(DiscordServer $server): array
    {
        return [
            'discord_id' => $server->discordId(),
            'name' => $server->name(),
            'icon' => $server->icon(),
            'settings' => [
                'welcome_channel_id' => $server->welcomeChannelId(),
                'bye_channel_id' => $server->byeChannelId(),
                'staff_role_id' => $server->staffRoleId(),
                'quick_leave_filter_enabled' => $server->quickLeaveFilterEnabled(),
                'quick_leave_delay_minutes' => $server->quickLeaveDelayMinutes(),
            ],
            'lifecycle' => [
                'active' => $server->active(),
                'last_seen_at' => $server->lastSeenAt()->format(\DateTimeInterface::ATOM),
                'inactive_at' => $server->inactiveAt()?->format(\DateTimeInterface::ATOM),
            ],
        ];
    }

    /**
     * @return array{
     *     ranks: list<array{id: int, discord_id: string, name: string, percentage: int, bye_title: ?string, is_staff: bool, welcome_messages: list<array{id: int, message: string}>, bye_messages: list<array{id: int, message: string}>}>,
     *     roles: list<array{id: int, name: string, percentage: int, emoji: array{source: string, unicode: ?string, id: ?string, name: ?string, animated: bool, markup: string, cdn_url: ?string}, stats: list<array{id: int, name: string, percentage: int}>}>,
     *     stats: list<array{id: int, name: string}>,
     *     elements: list<array{id: int, name: string, emoji: array{source: string, unicode: ?string, id: ?string, name: ?string, animated: bool, markup: string, cdn_url: ?string}}>
     * }
     */
    private function cataloguePayload(EntityManagerInterface $entityManager, DiscordServer $server, bool $includeMessageXpFilters): array
    {
        $progression = $server->progressionSettings();
        unset($progression['role_xp_bonuses']);
        if (!$includeMessageXpFilters) {
            unset($progression['excluded_message_prefixes']);
        }

        return [
            'ranks' => array_map(
                fn (Rank $rank): array => [
                    'id' => (int) $rank->id(),
                    'discord_id' => $rank->discordId(),
                    'name' => $rank->name(),
                    'percentage' => $rank->percentage(),
                    'bye_title' => $rank->byeTitle(),
                    'is_staff' => $rank->isStaff(),
                    'welcome_messages' => $this->welcomeMessagesPayload($entityManager, $server, $rank),
                    'bye_messages' => $this->byeMessagesPayload($entityManager, $server, $rank),
                ],
                $entityManager->getRepository(Rank::class)->findBy(['server' => $server], ['percentage' => 'ASC', 'name' => 'ASC']),
            ),
            'roles' => array_map(
                fn (CharacterRole $role): array => [
                    'id' => (int) $role->id(),
                    'name' => $role->name(),
                    'percentage' => $role->percentage(),
                    'emoji' => [
                        'source' => $role->emojiSource(),
                        'unicode' => $role->emojiUnicode(),
                        'id' => $role->emojiId(),
                        'name' => $role->emojiName(),
                        'animated' => $role->emojiAnimated(),
                        'markup' => $role->emojiMarkup(),
                        'cdn_url' => $role->emojiCdnUrl(),
                    ],
                    'stats' => $this->roleStatsPayload($entityManager, $role),
                ],
                $entityManager->getRepository(CharacterRole::class)->findBy(['server' => $server], ['percentage' => 'ASC', 'name' => 'ASC']),
            ),
            'stats' => array_map(
                static fn (Stat $stat): array => [
                    'id' => (int) $stat->id(),
                    'name' => $stat->name(),
                ],
                $entityManager->getRepository(Stat::class)->findBy(['server' => $server], ['name' => 'ASC']),
            ),
            'elements' => array_map(
                static fn (Element $element): array => [
                    'id' => (int) $element->id(),
                    'name' => $element->name(),
                    'emoji' => [
                        'source' => $element->emojiSource(),
                        'unicode' => $element->emojiUnicode(),
                        'id' => $element->emojiId(),
                        'name' => $element->emojiName(),
                        'animated' => $element->emojiAnimated(),
                        'markup' => $element->emojiMarkup(),
                        'cdn_url' => $element->emojiCdnUrl(),
                    ],
                ],
                $entityManager->getRepository(Element::class)->findBy(['server' => $server], ['name' => 'ASC']),
            ),
            'progression' => $progression,
        ];
    }

    /**
     * @return list<array{id: int, name: string, percentage: int}>
     */
    private function roleStatsPayload(EntityManagerInterface $entityManager, CharacterRole $role): array
    {
        return array_map(
            static fn (RoleStat $roleStat): array => [
                'id' => (int) $roleStat->stat()->id(),
                'name' => $roleStat->stat()->name(),
                'percentage' => $roleStat->percentage(),
            ],
            $entityManager->getRepository(RoleStat::class)->findBy(['role' => $role], ['percentage' => 'ASC']),
        );
    }

    /**
     * @return list<array{id: int, message: string}>
     */
    private function welcomeMessagesPayload(EntityManagerInterface $entityManager, DiscordServer $server, Rank $rank): array
    {
        return array_map(
            static fn (WelcomeMessage $message): array => [
                'id' => (int) $message->id(),
                'message' => $message->message(),
            ],
            $entityManager->getRepository(WelcomeMessage::class)->findBy(['server' => $server, 'rank' => $rank], ['id' => 'ASC']),
        );
    }

    /**
     * @return list<array{id: int, message: string}>
     */
    private function byeMessagesPayload(EntityManagerInterface $entityManager, DiscordServer $server, Rank $rank): array
    {
        return array_map(
            static fn (ByeMessage $message): array => [
                'id' => (int) $message->id(),
                'message' => $message->message(),
            ],
            $entityManager->getRepository(ByeMessage::class)->findBy(['server' => $server, 'rank' => $rank], ['id' => 'ASC']),
        );
    }
}
