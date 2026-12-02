<?php

declare(strict_types=1);

namespace App\Discord;

interface DiscordApiClientInterface
{
    public function exchangeCodeForAccessToken(string $code, string $redirectUri): string;

    /**
     * @return array<string, mixed>
     */
    public function fetchCurrentUser(string $accessToken): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchCurrentUserGuilds(string $accessToken): array;
}
