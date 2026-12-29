<?php

declare(strict_types=1);

namespace App\Controller;

use App\Backoffice\CatalogValidator;
use App\Entity\CharacterRole;
use App\Entity\DiscordServer;
use App\Entity\Element;
use App\Entity\GachaUser;
use App\Entity\ProgressionRecord;
use App\Entity\Rank;
use App\Entity\Stat;
use App\Entity\UserStat;
use App\Progression\ElementGranter;
use App\Progression\ProgressionRecordKeeper;
use App\Progression\ProgressionService;
use App\Progression\ProgressionStats;
use App\Progression\StatAllocator;
use App\Progression\XpAwardContext;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ApiDiscordServerUserController extends AbstractController
{
    public function __construct(private readonly ProgressionService $progression)
    {
    }

    #[Route('/api/discord-servers/{discordId}/users/{userDiscordId}/xp', name: 'api_discord_server_user_grant_xp', methods: ['POST'])]
    public function grantXp(string $discordId, string $userDiscordId, Request $request, EntityManagerInterface $entityManager, ProgressionService $progression, StatAllocator $statAllocator, ElementGranter $elementGranter, ProgressionRecordKeeper $records, ProgressionStats $stats): JsonResponse
    {
        $payload = $this->jsonPayload($request);
        if (null === $payload || !\is_string($payload['source'] ?? null) || !\in_array($payload['source'], ['message', 'voice'], true)
            || !\is_string($payload['channel_id'] ?? null) || !preg_match('/^[0-9]{1,32}$/D', $payload['channel_id'])) {
            return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
        }
        $displayName = $payload['display_name'] ?? null;
        if (null !== $displayName && (!\is_string($displayName) || '' === trim($displayName)
            || mb_strlen(trim($displayName)) > ProgressionRecord::PLAYER_NAME_MAX_LENGTH)) {
            return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
        }
        $displayName = null === $displayName ? null : trim($displayName);
        $contextFields = array_intersect_key($payload, array_flip(['boosting', 'role_ids', 'message_length', 'channel_message_count', 'mention_penalty', 'solo', 'streaming']));
        $context = [] === $contextFields ? null : XpAwardContext::fromPayload($payload['source'], $contextFields);
        if ([] !== $contextFields && !$context instanceof XpAwardContext) {
            return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
        }
        $server = $this->serverOr404($entityManager, $discordId);
        if (!$server instanceof DiscordServer) {
            return $this->json(['error' => 'server_not_found'], Response::HTTP_NOT_FOUND);
        }
        if (!$server->active()) {
            return $this->json(['error' => 'server_inactive'], Response::HTTP_CONFLICT);
        }

        $entityManager->beginTransaction();
        try {
            $user = $entityManager->getRepository(GachaUser::class)->createQueryBuilder('player')
                ->where('player.server = :server AND player.discordId = :discordId')
                ->setParameter('server', $server)
                ->setParameter('discordId', $userDiscordId)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();
            if (!$user instanceof GachaUser) {
                $entityManager->rollback();

                return $this->json(['error' => 'user_not_found'], Response::HTTP_NOT_FOUND);
            }
            $result = $progression->grant($user, $payload['source'], $payload['channel_id'], $context);
            $elementGranter->grantForProgression($user, $result['rank_ups'], $result['new_constellations']);
            $statAllocator->allocate($user);
            $entityManager->flush();
            if ($result['gain'] > 0) {
                $records->record($user, $displayName, [] !== $result['rank_ups'] || $result['new_constellations'] > 0);
                // Après les hauts-faits, qui verrouillent le serveur : les gains d'un même salon s'enchaînent.
                $stats->addChannelXp($server, $payload['channel_id'], $result['gain']);
                $entityManager->flush();
            }
            $entityManager->commit();

            return $this->json(['progression' => $result, 'user' => $this->userPayload($entityManager, $user)]);
        } catch (\DomainException $exception) {
            $entityManager->rollback();

            return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        } catch (\Throwable $exception) {
            $entityManager->rollback();
            throw $exception;
        }
    }

    #[Route('/api/discord-servers/{discordId}/users/{userDiscordId}', name: 'api_discord_server_users_ensure', methods: ['PUT'])]
    public function ensure(
        string $discordId,
        string $userDiscordId,
        Request $request,
        EntityManagerInterface $entityManager,
        CatalogValidator $catalogValidator,
        StatAllocator $statAllocator,
    ): JsonResponse {
        $payload = $this->jsonPayload($request);
        if (null === $payload) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $server = $this->serverOr404($entityManager, $discordId);
        if (!$server instanceof DiscordServer) {
            return $this->json(['error' => 'server_not_found'], Response::HTTP_NOT_FOUND);
        }
        if (!$server->active()) {
            return $this->json(['error' => 'server_inactive'], Response::HTTP_CONFLICT);
        }

        $validation = $catalogValidator->validateServer($server);
        if (!$validation->ready()) {
            return $this->json([
                'error' => 'catalogue_not_ready',
                'validation' => $validation->toArray(),
            ], Response::HTTP_CONFLICT);
        }

        $user = $entityManager->getRepository(GachaUser::class)->findOneBy(['server' => $server, 'discordId' => $userDiscordId]);
        $created = false;
        if (!$user instanceof GachaUser) {
            $user = new GachaUser($server, $userDiscordId);
            $entityManager->persist($user);
            $created = true;
        }

        $assignmentError = $this->applyEnsureAssignments($entityManager, $server, $user, $payload);
        if ($assignmentError instanceof JsonResponse) {
            return $assignmentError;
        }

        $entityManager->flush();

        if (false !== ($payload['initialize_stats'] ?? true)) {
            // Même verrou que le gain d'XP : les stats sont lues après le verrou pour ne pas distribuer deux fois.
            $entityManager->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($server, $user, $statAllocator): void {
                $entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
                $this->initializeMissingStats($entityManager, $server, $user);
                $entityManager->flush();
                $statAllocator->allocate($user);
            });
        }

        return $this->json([
            'user' => $this->userPayload($entityManager, $user),
        ], $created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    #[Route('/api/discord-servers/{discordId}/users/{userDiscordId}', name: 'api_discord_server_users_update', methods: ['PATCH'])]
    public function update(
        string $discordId,
        string $userDiscordId,
        Request $request,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $payload = $this->jsonPayload($request);
        if (null === $payload) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $server = $this->serverOr404($entityManager, $discordId);
        if (!$server instanceof DiscordServer) {
            return $this->json(['error' => 'server_not_found'], Response::HTTP_NOT_FOUND);
        }
        if (!$server->active()) {
            return $this->json(['error' => 'server_inactive'], Response::HTTP_CONFLICT);
        }

        $user = $this->userOr404($entityManager, $server, $userDiscordId);
        if (!$user instanceof GachaUser) {
            return $this->json(['error' => 'user_not_found'], Response::HTTP_NOT_FOUND);
        }

        $assignmentError = $this->applyExplicitAssignments($entityManager, $server, $user, $payload);
        if ($assignmentError instanceof JsonResponse) {
            return $assignmentError;
        }

        $entityManager->flush();

        return $this->json([
            'user' => $this->userPayload($entityManager, $user),
        ]);
    }

    #[Route('/api/discord-servers/{discordId}/users/{userDiscordId}/stats', name: 'api_discord_server_users_stats_upsert', methods: ['PUT'])]
    public function upsertStats(
        string $discordId,
        string $userDiscordId,
        Request $request,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $payload = $this->jsonPayload($request);
        if (null === $payload) {
            return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $server = $this->serverOr404($entityManager, $discordId);
        if (!$server instanceof DiscordServer) {
            return $this->json(['error' => 'server_not_found'], Response::HTTP_NOT_FOUND);
        }
        if (!$server->active()) {
            return $this->json(['error' => 'server_inactive'], Response::HTTP_CONFLICT);
        }

        $user = $this->userOr404($entityManager, $server, $userDiscordId);
        if (!$user instanceof GachaUser) {
            return $this->json(['error' => 'user_not_found'], Response::HTTP_NOT_FOUND);
        }

        $stats = $payload['stats'] ?? null;
        if (!\is_array($stats)) {
            return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
        }

        $normalizedStats = [];
        $seenStatIds = [];
        foreach ($stats as $statPayload) {
            if (!\is_array($statPayload)) {
                return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
            }

            $statId = $this->positiveInt($statPayload, 'id');
            $value = $this->intValue($statPayload, 'value');
            if (null === $statId || null === $value) {
                return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
            }
            if (isset($seenStatIds[$statId])) {
                return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
            }

            $stat = $this->statOr404($entityManager, $server, $statId);
            if (!$stat instanceof Stat) {
                return $this->json(['error' => 'stat_not_found'], Response::HTTP_NOT_FOUND);
            }

            $seenStatIds[$statId] = true;
            $normalizedStats[] = [$stat, $value];
        }

        foreach ($normalizedStats as [$stat, $value]) {
            $userStat = $entityManager->getRepository(UserStat::class)->findOneBy(['user' => $user, 'stat' => $stat]);
            if (!$userStat instanceof UserStat) {
                $entityManager->persist(new UserStat($user, $stat, $value));
            } else {
                $userStat->updateValue($value);
            }
        }

        $entityManager->flush();

        return $this->json([
            'user' => $this->userPayload($entityManager, $user),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyEnsureAssignments(
        EntityManagerInterface $entityManager,
        DiscordServer $server,
        GachaUser $user,
        array $payload,
    ): ?JsonResponse {
        $assignmentError = $this->applyExplicitAssignments($entityManager, $server, $user, $payload);
        if ($assignmentError instanceof JsonResponse) {
            return $assignmentError;
        }

        if (!$user->rank() instanceof Rank) {
            $rank = $this->defaultRank($entityManager, $server);
            if (!$rank instanceof Rank) {
                return $this->json(['error' => 'rank_catalogue_empty'], Response::HTTP_CONFLICT);
            }
            $user->updateRank($rank);
        }

        if (!$user->role() instanceof CharacterRole) {
            $role = $this->defaultRole($entityManager, $server);
            if (!$role instanceof CharacterRole) {
                return $this->json(['error' => 'role_catalogue_empty'], Response::HTTP_CONFLICT);
            }
            $user->updateRole($role);
        }

        if ($user->elements()->isEmpty()) {
            $element = $this->defaultElement($entityManager, $server);
            if (!$element instanceof Element) {
                return $this->json(['error' => 'element_catalogue_empty'], Response::HTTP_CONFLICT);
            }
            $user->addElement($element);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyExplicitAssignments(
        EntityManagerInterface $entityManager,
        DiscordServer $server,
        GachaUser $user,
        array $payload,
    ): ?JsonResponse {
        if (true === ($payload['staff'] ?? false)) {
            $rank = $this->staffRank($entityManager, $server);
            if (!$rank instanceof Rank) {
                return $this->json(['error' => 'staff_rank_not_found'], Response::HTTP_CONFLICT);
            }
            $this->progression->applyStaffShortcut($user, $rank);
        } elseif (\array_key_exists('rank_id', $payload)) {
            $rankId = $this->positiveInt($payload, 'rank_id');
            if (null === $rankId) {
                return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
            }

            $rank = $this->rankOr404($entityManager, $server, $rankId);
            if (!$rank instanceof Rank) {
                return $this->json(['error' => 'rank_not_found'], Response::HTTP_NOT_FOUND);
            }
            $user->updateRank($rank);
        }

        if (\array_key_exists('role_id', $payload)) {
            $roleId = $this->positiveInt($payload, 'role_id');
            if (null === $roleId) {
                return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
            }

            $role = $this->roleOr404($entityManager, $server, $roleId);
            if (!$role instanceof CharacterRole) {
                return $this->json(['error' => 'role_not_found'], Response::HTTP_NOT_FOUND);
            }
            $user->updateRole($role);
        }

        if (\array_key_exists('element_ids', $payload)) {
            $elementIds = $payload['element_ids'];
            if (!\is_array($elementIds)) {
                return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
            }

            $elements = [];
            foreach ($elementIds as $elementId) {
                if (!\is_int($elementId) && (!\is_string($elementId) || !ctype_digit($elementId))) {
                    return $this->json(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
                }

                $element = $this->elementOr404($entityManager, $server, (int) $elementId);
                if (!$element instanceof Element) {
                    return $this->json(['error' => 'element_not_found'], Response::HTTP_NOT_FOUND);
                }
                $elements[] = $element;
            }
            $user->replaceElements($elements);
        }

        return null;
    }

    private function initializeMissingStats(EntityManagerInterface $entityManager, DiscordServer $server, GachaUser $user): void
    {
        foreach ($entityManager->getRepository(Stat::class)->findBy(['server' => $server], ['name' => 'ASC']) as $stat) {
            if (!$stat instanceof Stat) {
                continue;
            }

            $userStat = $entityManager->getRepository(UserStat::class)->findOneBy(['user' => $user, 'stat' => $stat]);
            if (!$userStat instanceof UserStat) {
                $entityManager->persist(new UserStat($user, $stat, 0));
            }
        }
    }

    private function serverOr404(EntityManagerInterface $entityManager, string $discordId): ?DiscordServer
    {
        $server = $entityManager->getRepository(DiscordServer::class)->findOneBy(['discordId' => $discordId]);

        return $server instanceof DiscordServer ? $server : null;
    }

    private function userOr404(EntityManagerInterface $entityManager, DiscordServer $server, string $discordId): ?GachaUser
    {
        $user = $entityManager->getRepository(GachaUser::class)->findOneBy(['server' => $server, 'discordId' => $discordId]);

        return $user instanceof GachaUser ? $user : null;
    }

    private function rankOr404(EntityManagerInterface $entityManager, DiscordServer $server, int $rankId): ?Rank
    {
        $rank = $entityManager->getRepository(Rank::class)->findOneBy(['id' => $rankId, 'server' => $server]);

        return $rank instanceof Rank ? $rank : null;
    }

    private function roleOr404(EntityManagerInterface $entityManager, DiscordServer $server, int $roleId): ?CharacterRole
    {
        $role = $entityManager->getRepository(CharacterRole::class)->findOneBy(['id' => $roleId, 'server' => $server]);

        return $role instanceof CharacterRole ? $role : null;
    }

    private function elementOr404(EntityManagerInterface $entityManager, DiscordServer $server, int $elementId): ?Element
    {
        $element = $entityManager->getRepository(Element::class)->findOneBy(['id' => $elementId, 'server' => $server]);

        return $element instanceof Element ? $element : null;
    }

    private function statOr404(EntityManagerInterface $entityManager, DiscordServer $server, int $statId): ?Stat
    {
        $stat = $entityManager->getRepository(Stat::class)->findOneBy(['id' => $statId, 'server' => $server]);

        return $stat instanceof Stat ? $stat : null;
    }

    private function staffRank(EntityManagerInterface $entityManager, DiscordServer $server): ?Rank
    {
        $ranks = $entityManager->getRepository(Rank::class)->findBy(['server' => $server, 'staff' => true], ['percentage' => 'ASC', 'name' => 'ASC'], 1);
        $rank = $ranks[0] ?? null;

        return $rank instanceof Rank ? $rank : null;
    }

    private function defaultRank(EntityManagerInterface $entityManager, DiscordServer $server): ?Rank
    {
        $ranks = $entityManager->getRepository(Rank::class)->findBy(['server' => $server], ['percentage' => 'ASC', 'name' => 'ASC']);
        $progressionRankIds = array_filter($server->progressionSettings()['rank_ids'] ?? [], static fn (mixed $id): bool => null !== $id);
        if (5 === \count($progressionRankIds)) {
            $ranks = array_values(array_filter($ranks, static fn (Rank $rank): bool => \in_array((int) $rank->id(), $progressionRankIds, true)));
        }

        if ([] === $ranks) {
            return null;
        }

        return $this->weightedPick($ranks, static fn (Rank $rank): int => $rank->percentage(), false);
    }

    private function defaultRole(EntityManagerInterface $entityManager, DiscordServer $server): ?CharacterRole
    {
        $roles = $entityManager->getRepository(CharacterRole::class)->findBy(['server' => $server], ['percentage' => 'ASC', 'name' => 'ASC']);
        if ([] === $roles) {
            return null;
        }

        return $this->weightedPick($roles, static fn (CharacterRole $role): int => $role->percentage());
    }

    private function defaultElement(EntityManagerInterface $entityManager, DiscordServer $server): ?Element
    {
        $elements = $entityManager->getRepository(Element::class)->findBy(['server' => $server], ['name' => 'ASC']);
        if ([] === $elements) {
            return null;
        }

        $element = $elements[random_int(0, \count($elements) - 1)];

        return $element instanceof Element ? $element : null;
    }

    /**
     * @template T of object
     *
     * @param list<T>          $items
     * @param callable(T): int $weight
     *
     * @return T
     */
    private function weightedPick(array $items, callable $weight, bool $requireHundred = true): object
    {
        $total = array_sum(array_map(static fn (object $item): int => max(0, $weight($item)), $items));
        if ($total <= 0 || ($requireHundred && 100 !== $total)) {
            throw new \LogicException('A percentage distribution must total exactly 100.');
        }

        $point = random_int(1, $total);
        $cumulative = 0;
        foreach ($items as $item) {
            $cumulative += max(0, $weight($item));
            if ($point <= $cumulative) {
                return $item;
            }
        }

        return $items[array_key_last($items)];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jsonPayload(Request $request): ?array
    {
        if ('' === trim($request->getContent())) {
            return [];
        }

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
    private function positiveInt(array $payload, string $key): ?int
    {
        $value = $payload[$key] ?? null;
        if (\is_int($value) && $value > 0) {
            return $value;
        }

        if (\is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function intValue(array $payload, string $key): ?int
    {
        $value = $payload[$key] ?? null;
        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value) && preg_match('/^-?\d+$/', $value)) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(EntityManagerInterface $entityManager, GachaUser $user): array
    {
        return [
            'id' => (int) $user->id(),
            'discord_id' => $user->discordId(),
            'rank' => $this->rankPayload($user->rank()),
            'role' => $this->rolePayload($user->role()),
            'elements' => array_map(
                static fn (Element $element): array => ['id' => (int) $element->id(), 'name' => $element->name()],
                $user->elements()->toArray(),
            ),
            'stats' => $this->userStatsPayload($entityManager, $user),
            'progression' => [
                'xp' => $user->progressionXp(),
                'total_xp' => $user->totalXp(),
                'constellations' => $user->constellations(),
            ],
        ];
    }

    /**
     * @return array{id: int, discord_id: string, name: string, is_staff: bool}|null
     */
    private function rankPayload(?Rank $rank): ?array
    {
        if (!$rank instanceof Rank) {
            return null;
        }

        return [
            'id' => (int) $rank->id(),
            'discord_id' => $rank->discordId(),
            'name' => $rank->name(),
            'is_staff' => $rank->isStaff(),
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function rolePayload(?CharacterRole $role): ?array
    {
        if (!$role instanceof CharacterRole) {
            return null;
        }

        return [
            'id' => (int) $role->id(),
            'name' => $role->name(),
        ];
    }

    /**
     * @return list<array{id: int, name: string, value: int}>
     */
    private function userStatsPayload(EntityManagerInterface $entityManager, GachaUser $user): array
    {
        /** @var list<UserStat> $userStats */
        $userStats = $entityManager->createQueryBuilder()
            ->select('userStat')
            ->from(UserStat::class, 'userStat')
            ->innerJoin('userStat.stat', 'statEntity')
            ->andWhere('userStat.user = :user')
            ->setParameter('user', $user)
            ->orderBy('statEntity.name', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (UserStat $userStat): array => [
                'id' => (int) $userStat->stat()->id(),
                'name' => $userStat->stat()->name(),
                'value' => $userStat->value(),
            ],
            $userStats,
        );
    }
}
