<?php

declare(strict_types=1);

namespace App\Discord;

use Psr\Cache\CacheItemPoolInterface;

/** Détermine quels salons sont publics d'après les permissions Discord. */
final readonly class ChannelVisibility
{
    private const int ADMINISTRATOR = 1 << 3;
    private const int VIEW_CHANNEL = 1 << 10;

    public function __construct(
        private DiscordGuildResourcesClientInterface $client,
        private CacheItemPoolInterface $cache,
        private int $ttlSeconds,
    ) {
    }

    /**
     * Salons visibles par @everyone, ou par le rôle membre s'il est fourni.
     * Liste vide si Discord est indisponible : dans le doute, aucun nom n'est montré.
     *
     * @return list<string>
     */
    public function publicChannelIds(string $guildId, ?string $memberRoleId): array
    {
        try {
            $item = $this->cache->getItem('discord_public_channels_'.sha1($guildId.':'.$memberRoleId));
            if ($this->ttlSeconds > 0 && $item->isHit()) {
                /** @var list<string> $cached */
                $cached = $item->get();

                return $cached;
            }

            $ids = $this->compute($guildId, $memberRoleId);
            if ($this->ttlSeconds > 0) {
                $item->set($ids);
                $item->expiresAfter($this->ttlSeconds);
                $this->cache->save($item);
            }

            return $ids;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private function compute(string $guildId, ?string $memberRoleId): array
    {
        $permissions = [];
        foreach ($this->client->fetchGuildRoles($guildId) as $role) {
            if (\is_string($role['id'] ?? null)) {
                $permissions[$role['id']] = (int) ($role['permissions'] ?? 0);
            }
        }
        // Le rôle @everyone porte l'identifiant du serveur.
        $everyone = $permissions[$guildId] ?? 0;
        $audiences = [null];
        if (null !== $memberRoleId && isset($permissions[$memberRoleId])) {
            $audiences[] = $memberRoleId;
        }

        $ids = [];
        foreach ($this->client->fetchGuildChannels($guildId) as $channel) {
            if (!\is_string($channel['id'] ?? null)) {
                continue;
            }
            foreach ($audiences as $roleId) {
                if ($this->canView($channel, $guildId, $everyone, $roleId, $permissions[$roleId ?? $guildId] ?? 0)) {
                    $ids[] = $channel['id'];
                    break;
                }
            }
        }

        return $ids;
    }

    /** @param array<string, mixed> $channel */
    private function canView(array $channel, string $guildId, int $everyone, ?string $roleId, int $rolePermissions): bool
    {
        $allowed = $everyone | $rolePermissions;
        if (0 !== ($allowed & self::ADMINISTRATOR)) {
            return true;
        }

        $overwrites = [];
        foreach (\is_array($channel['permission_overwrites'] ?? null) ? $channel['permission_overwrites'] : [] as $overwrite) {
            if (\is_array($overwrite) && \is_string($overwrite['id'] ?? null)) {
                $overwrites[$overwrite['id']] = $overwrite;
            }
        }
        // Discord applique d'abord l'exception de @everyone, puis celle du rôle.
        foreach ([$guildId, $roleId] as $id) {
            if (null !== $id && isset($overwrites[$id])) {
                $allowed &= ~(int) ($overwrites[$id]['deny'] ?? 0);
                $allowed |= (int) ($overwrites[$id]['allow'] ?? 0);
            }
        }

        return 0 !== ($allowed & self::VIEW_CHANNEL);
    }
}
