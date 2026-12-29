<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\ProgressionRecordCategory;
use App\Tests\Support\DatabaseResetter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class BotDiscordServerApiControllerTest extends WebTestCase
{
    use DatabaseResetter;

    private const string BOT_CLIENT_ID = 'gachamelia-test-bot';
    private const string BOT_CLIENT_SECRET = 'test-bot-secret';

    public function testDiscordServerRouteRequiresBotBearerToken(): void
    {
        $client = self::createClient();

        $client->request('POST', '/api/discord-servers', server: [
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => 'server-icon',
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertResponseHeaderSame('www-authenticate', 'Bearer');
        $this->assertJsonPayloadContains(['error' => 'unauthorized']);
    }

    public function testBotCanCreateMinimalDiscordServer(): void
    {
        $client = self::createClient();
        $this->resetDatabase();

        $client->request('POST', '/api/discord-servers', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => 'server-icon',
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertJsonPayloadContains([
            'server' => [
                'discord_id' => '123456789',
                'name' => 'Serveur Test',
                'icon' => 'server-icon',
                'settings' => [
                    'welcome_channel_id' => null,
                    'bye_channel_id' => null,
                    'staff_role_id' => null,
                    'quick_leave_filter_enabled' => false,
                    'quick_leave_delay_minutes' => 10,
                ],
            ],
        ]);

        $row = $this->connection()->fetchAssociative('SELECT discord_id, name, icon FROM discord_servers WHERE discord_id = ?', ['123456789']);

        self::assertSame([
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => 'server-icon',
        ], $row);

        $client->request('GET', '/api/discord-servers/123456789/catalogue', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame([
            'ready' => false,
            'errors' => ['missing_non_staff_rank', 'empty_roles', 'empty_elements'],
            'warnings' => ['empty_stats', 'missing_welcome_channel', 'missing_bye_channel', 'empty_welcome_messages', 'empty_bye_messages'],
        ], $this->jsonPayload($client)['validation'] ?? null);
    }

    public function testBotCanRefreshKnownDiscordServerCache(): void
    {
        $client = self::createClient();
        $this->resetDatabase();

        $this->connection()->insert('discord_servers', [
            'discord_id' => '123456789',
            'name' => 'Ancien nom',
            'icon' => 'old-icon',
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        $client->request('POST', '/api/discord-servers', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'discord_id' => '123456789',
            'name' => 'Nouveau nom',
            'icon' => null,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $this->assertJsonPayloadContains([
            'server' => [
                'discord_id' => '123456789',
                'name' => 'Nouveau nom',
                'icon' => null,
                'settings' => [
                    'welcome_channel_id' => null,
                    'bye_channel_id' => null,
                    'staff_role_id' => null,
                    'quick_leave_filter_enabled' => false,
                    'quick_leave_delay_minutes' => 10,
                ],
            ],
        ]);

        $row = $this->connection()->fetchAssociative('SELECT discord_id, name, icon FROM discord_servers WHERE discord_id = ?', ['123456789']);

        self::assertSame([
            'discord_id' => '123456789',
            'name' => 'Nouveau nom',
            'icon' => null,
        ], $row);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM discord_servers WHERE discord_id = ?', ['123456789']));
    }

    public function testBotCanDeactivateAndReactivateServerLifecycle(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $token = $this->requestAccessToken($client);

        $client->request('POST', '/api/discord-servers', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
        ], JSON_THROW_ON_ERROR));

        $lifecycle = $this->jsonPayload($client)['server']['lifecycle'] ?? null;
        self::assertIsArray($lifecycle);
        self::assertTrue($lifecycle['active'] ?? false);
        self::assertIsString($lifecycle['last_seen_at'] ?? null);
        self::assertNull($lifecycle['inactive_at'] ?? null);

        $client->request('DELETE', '/api/discord-servers/123456789', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $client->request('DELETE', '/api/discord-servers/123456789', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $client->request('PATCH', '/api/discord-servers/123456789/settings', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertJsonPayloadContains(['error' => 'server_inactive']);

        $client->request('PUT', '/api/discord-emojis', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'source' => 'server',
            'discord_server_id' => '123456789',
            'emojis' => [],
        ], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertJsonPayloadContains(['error' => 'server_inactive']);

        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertJsonPayloadContains(['error' => 'server_inactive']);

        $client->request('GET', '/api/discord-servers/123456789/catalogue', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->jsonPayload($client)['server']['lifecycle']['active'] ?? true);

        $client->request('POST', '/api/discord-servers', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'discord_id' => '123456789',
            'name' => 'Serveur revenu',
        ], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertTrue($this->jsonPayload($client)['server']['lifecycle']['active'] ?? false);
        self::assertNull($this->jsonPayload($client)['server']['lifecycle']['inactive_at'] ?? null);
    }

    public function testBotCanRefreshServerEmojiCacheSnapshot(): void
    {
        $client = self::createClient();
        $this->resetDatabase();

        $this->connection()->insert('discord_servers', [
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => null,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        $client->request('PUT', '/api/discord-emojis', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'source' => 'server',
            'discord_server_id' => '123456789',
            'emojis' => [
                ['id' => '111111111111111111', 'name' => 'aube', 'animated' => false, 'available' => true],
                ['id' => '222222222222222222', 'name' => 'eclipse', 'animated' => true, 'available' => true],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $this->assertJsonPayloadContains([
            'cache' => [
                'source' => 'server',
                'cache_key' => 'server:123456789',
                'received' => 2,
                'available' => 2,
            ],
        ]);

        self::assertSame([
            [
                'cache_key' => 'server:123456789',
                'source' => 'server',
                'discord_id' => '111111111111111111',
                'name' => 'aube',
                'animated' => 0,
                'available' => 1,
            ],
            [
                'cache_key' => 'server:123456789',
                'source' => 'server',
                'discord_id' => '222222222222222222',
                'name' => 'eclipse',
                'animated' => 1,
                'available' => 1,
            ],
        ], $this->connection()->fetchAllAssociative(
            'SELECT cache_key, source, discord_id, name, animated, available FROM discord_emojis WHERE cache_key = ? AND source = ? ORDER BY discord_id',
            ['server:123456789', 'server'],
        ));

        $client->request('PUT', '/api/discord-emojis', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'source' => 'server',
            'discord_server_id' => '123456789',
            'emojis' => [
                ['id' => '222222222222222222', 'name' => 'eclipse_new', 'animated' => true, 'available' => true],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();

        self::assertSame([
            ['discord_id' => '111111111111111111', 'name' => 'aube', 'available' => 0],
            ['discord_id' => '222222222222222222', 'name' => 'eclipse_new', 'available' => 1],
        ], $this->connection()->fetchAllAssociative(
            'SELECT discord_id, name, available FROM discord_emojis WHERE cache_key = ? AND source = ? ORDER BY discord_id',
            ['server:123456789', 'server'],
        ));
    }

    public function testEmojiSnapshotRejectsMalformedEntriesWithoutMutatingTheCache(): void
    {
        $client = self::createClient();
        $this->resetDatabase();

        $this->connection()->insert('discord_servers', [
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => null,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $serverId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('discord_emojis', [
            'server_id' => $serverId,
            'cache_key' => 'server:123456789',
            'source' => 'server',
            'discord_id' => '111111111111111111',
            'name' => 'aube',
            'animated' => 0,
            'available' => 1,
            'last_seen_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        $client->request('PUT', '/api/discord-emojis', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'source' => 'server',
            'discord_server_id' => '123456789',
            'emojis' => [
                ['id' => '222222222222222222', 'name' => 'eclipse', 'animated' => false, 'available' => true],
                ['id' => '333333333333333333'],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertJsonPayloadContains(['error' => 'invalid_payload']);
        self::assertSame([
            ['discord_id' => '111111111111111111', 'name' => 'aube', 'available' => 1],
        ], $this->connection()->fetchAllAssociative(
            'SELECT discord_id, name, available FROM discord_emojis WHERE cache_key = ? ORDER BY discord_id',
            ['server:123456789'],
        ));
    }

    public function testEmojiSnapshotRejectsDuplicateDiscordIds(): void
    {
        $client = self::createClient();
        $this->resetDatabase();

        $this->connection()->insert('discord_servers', [
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => null,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        $client->request('PUT', '/api/discord-emojis', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'source' => 'server',
            'discord_server_id' => '123456789',
            'emojis' => [
                ['id' => '222222222222222222', 'name' => 'eclipse', 'animated' => false, 'available' => true],
                ['id' => '222222222222222222', 'name' => 'eclipse-bis', 'animated' => false, 'available' => true],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertJsonPayloadContains(['error' => 'invalid_payload']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM discord_emojis'));
    }

    public function testBotCanReadCompleteServerCatalogueSnapshot(): void
    {
        $client = self::createClient();
        $this->resetDatabase();

        $this->connection()->insert('discord_servers', [
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => 'server-icon',
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $serverId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('discord_servers', [
            'discord_id' => '987654321',
            'name' => 'Autre serveur',
            'icon' => null,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $otherServerId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('ranks', [
            'server_id' => $serverId,
            'discord_id' => 'rank-novice',
            'name' => 'Novice',
            'percentage' => 100,
            'bye_title' => 'Novice sortant',
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $rankId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('roles', [
            'server_id' => $serverId,
            'name' => 'Comète',
            'percentage' => 100,
            'emoji_source' => 'server',
            'emoji_unicode' => null,
            'emoji_id' => '123456789012345678',
            'emoji_name' => 'comete',
            'emoji_animated' => 0,
        ]);
        $roleId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('ranks', [
            'server_id' => $otherServerId,
            'discord_id' => 'rank-externe',
            'name' => 'Externe',
            'percentage' => 100,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        $this->connection()->insert('stats', [
            'server_id' => $serverId,
            'name' => 'Force',
        ]);
        $statId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('role_stats', [
            'server_id' => $serverId,
            'role_id' => $roleId,
            'stat_id' => $statId,
            'percentage' => 100,
        ]);

        $this->connection()->insert('welcome_messages', [
            'server_id' => $serverId,
            'rank_id' => $rankId,
            'message' => 'Bienvenue parmi nous.',
        ]);
        $welcomeMessageId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('bye_messages', [
            'server_id' => $serverId,
            'rank_id' => $rankId,
            'message' => 'À bientôt.',
        ]);
        $byeMessageId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('elements', [
            'server_id' => $serverId,
            'name' => 'Ambre',
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🌘',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $elementId = (int) $this->connection()->lastInsertId();

        $client->request('GET', '/api/discord-servers/123456789/catalogue', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
        ]);

        self::assertResponseIsSuccessful();
        $responsePayload = $this->jsonPayload($client);
        self::assertTrue($responsePayload['server']['lifecycle']['active'] ?? false);
        self::assertIsString($responsePayload['server']['lifecycle']['last_seen_at'] ?? null);
        self::assertNull($responsePayload['server']['lifecycle']['inactive_at'] ?? null);
        unset($responsePayload['server']['lifecycle']);

        self::assertSame([
            'server' => [
                'discord_id' => '123456789',
                'name' => 'Serveur Test',
                'icon' => 'server-icon',
                'settings' => [
                    'welcome_channel_id' => null,
                    'bye_channel_id' => null,
                    'staff_role_id' => null,
                    'quick_leave_filter_enabled' => false,
                    'quick_leave_delay_minutes' => 10,
                ],
            ],
            'validation' => [
                'ready' => true,
                'errors' => [],
                'warnings' => ['missing_welcome_channel', 'missing_bye_channel'],
            ],
            'catalogue' => [
                'ranks' => [[
                    'id' => $rankId,
                    'discord_id' => 'rank-novice',
                    'name' => 'Novice',
                    'percentage' => 100,
                    'bye_title' => 'Novice sortant',
                    'is_staff' => false,
                    'welcome_messages' => [[
                        'id' => $welcomeMessageId,
                        'message' => 'Bienvenue parmi nous.',
                    ]],
                    'bye_messages' => [[
                        'id' => $byeMessageId,
                        'message' => 'À bientôt.',
                    ]],
                ]],
                'roles' => [[
                    'id' => $roleId,
                    'name' => 'Comète',
                    'percentage' => 100,
                    'emoji' => [
                        'source' => 'server',
                        'unicode' => null,
                        'id' => '123456789012345678',
                        'name' => 'comete',
                        'animated' => false,
                        'markup' => '<:comete:123456789012345678>',
                        'cdn_url' => 'https://cdn.discordapp.com/emojis/123456789012345678.webp?size=64&quality=lossless',
                    ],
                    'stats' => [[
                        'id' => $statId,
                        'name' => 'Force',
                        'percentage' => 100,
                    ]],
                ]],
                'stats' => [[
                    'id' => $statId,
                    'name' => 'Force',
                ]],
                'elements' => [[
                    'id' => $elementId,
                    'name' => 'Ambre',
                    'emoji' => [
                        'source' => 'unicode',
                        'unicode' => '🌘',
                        'id' => null,
                        'name' => null,
                        'animated' => false,
                        'markup' => '🌘',
                        'cdn_url' => null,
                    ],
                ]],
                'progression' => array_diff_key(\App\Progression\ProgressionSettings::DEFAULTS, [
                    'excluded_message_prefixes' => true,
                    'role_xp_bonuses' => true,
                ]),
            ],
        ], $responsePayload);

        $this->connection()->update('discord_servers', ['progression_settings' => json_encode([
            'excluded_message_prefixes' => ['!'],
            'role_xp_bonuses' => [['role_id' => '333', 'bonus_cents' => 275]],
        ], JSON_THROW_ON_ERROR)], ['id' => $serverId]);
        $client->request('GET', '/api/discord-servers/123456789/catalogue?message_xp_filters=1', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
        ]);
        self::assertResponseIsSuccessful();
        $progression = $this->jsonPayload($client)['catalogue']['progression'];
        self::assertSame(['!'], $progression['excluded_message_prefixes']);
        self::assertArrayNotHasKey('role_xp_bonuses', $progression);

        $client->request('GET', '/api/discord-servers/000000000/catalogue', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertJsonPayloadContains(['error' => 'server_not_found']);
    }

    public function testBotCanUpdateServerSettingsAndReadThemInCatalogue(): void
    {
        $client = self::createClient();
        $this->resetDatabase();

        $this->connection()->insert('discord_servers', [
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => 'server-icon',
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        $token = $this->requestAccessToken($client);

        $client->request('PATCH', '/api/discord-servers/123456789/settings', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => '222222222222222222',
            'staff_role_id' => '333333333333333333',
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        self::assertSame([
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => '222222222222222222',
            'staff_role_id' => '333333333333333333',
            'quick_leave_filter_enabled' => false,
            'quick_leave_delay_minutes' => 10,
        ], $this->jsonPayload($client)['server']['settings']);

        self::assertSame([
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => '222222222222222222',
            'staff_role_id' => '333333333333333333',
        ], $this->connection()->fetchAssociative(
            'SELECT welcome_channel_id, bye_channel_id, staff_role_id FROM discord_servers WHERE discord_id = ?',
            ['123456789'],
        ));

        $client->request('PATCH', '/api/discord-servers/123456789/settings', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'bye_channel_id' => null,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        self::assertSame([
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => null,
            'staff_role_id' => '333333333333333333',
            'quick_leave_filter_enabled' => false,
            'quick_leave_delay_minutes' => 10,
        ], $this->jsonPayload($client)['server']['settings']);

        $client->request('GET', '/api/discord-servers/123456789/catalogue', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame([
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => null,
            'staff_role_id' => '333333333333333333',
            'quick_leave_filter_enabled' => false,
            'quick_leave_delay_minutes' => 10,
        ], $this->jsonPayload($client)['server']['settings']);
    }

    public function testSettingsRejectInvalidTypesAndOversizedDiscordIdsWithoutChangingValues(): void
    {
        $client = self::createClient();
        $this->resetDatabase();

        $this->connection()->insert('discord_servers', [
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => null,
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => '222222222222222222',
            'staff_role_id' => '333333333333333333',
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $token = $this->requestAccessToken($client);

        foreach ([
            ['staff_role_id' => []],
            ['welcome_channel_id' => str_repeat('1', 33)],
        ] as $payload) {
            $client->request('PATCH', '/api/discord-servers/123456789/settings', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
            ], content: json_encode($payload, JSON_THROW_ON_ERROR));

            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
            $this->assertJsonPayloadContains(['error' => 'invalid_payload']);
        }

        self::assertSame([
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => '222222222222222222',
            'staff_role_id' => '333333333333333333',
        ], $this->connection()->fetchAssociative(
            'SELECT welcome_channel_id, bye_channel_id, staff_role_id FROM discord_servers WHERE discord_id = ?',
            ['123456789'],
        ));
    }

    public function testBotCanEnsureRuntimeUserWithDefaultAssignmentsAndStats(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();

        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $payload = $this->jsonPayload($client);

        self::assertSame('42', $payload['user']['discord_id'] ?? null);
        self::assertSame([
            'id' => $catalogue['rank_id'],
            'discord_id' => 'rank-novice',
            'name' => 'Novice',
            'is_staff' => false,
        ], $payload['user']['rank']);
        self::assertSame([
            'id' => $catalogue['role_id'],
            'name' => 'Comète',
        ], $payload['user']['role']);
        self::assertCount(1, $payload['user']['elements']);
        self::assertContains($payload['user']['elements'][0]['id'], [$catalogue['element_id'], $catalogue['second_element_id']]);
        self::assertSame([
            ['id' => $catalogue['aura_stat_id'], 'name' => 'Aura', 'value' => 0],
            ['id' => $catalogue['force_stat_id'], 'name' => 'Force', 'value' => 0],
        ], $payload['user']['stats']);

        $userRow = $this->connection()->fetchAssociative('SELECT id, discord_id, rank_id, role_id FROM users WHERE server_id = ?', [$catalogue['server_id']]);
        self::assertSame('42', $userRow['discord_id']);
        self::assertSame($catalogue['rank_id'], (int) $userRow['rank_id']);
        self::assertSame($catalogue['role_id'], (int) $userRow['role_id']);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM users_elements WHERE user_id = ?', [$userRow['id']]));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM user_stats WHERE user_id = ? AND value = 0', [$userRow['id']]));
    }

    public function testEnsureRejectsCatalogueWhosePercentageTotalIsNotOneHundred(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();
        $this->connection()->update('ranks', ['percentage' => 80], ['id' => $catalogue['rank_id']]);

        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $payload = $this->jsonPayload($client);
        self::assertSame('catalogue_not_ready', $payload['error'] ?? null);
        self::assertContains('invalid_rank_percentage_total', $payload['validation']['errors'] ?? []);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM users'));
    }

    public function testNormalMemberCanDrawStaffRankFromItsPercentage(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();
        $this->connection()->update('ranks', ['percentage' => 0], ['id' => $catalogue['rank_id']]);
        $this->connection()->update('ranks', ['percentage' => 100], ['id' => $catalogue['staff_rank_id']]);

        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client),
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('Staff', $this->jsonPayload($client)['user']['rank']['name'] ?? null);
    }

    public function testBotCanForceStaffRankAndPatchRuntimeAssignments(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();

        $token = $this->requestAccessToken($client);
        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'staff' => true,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        self::assertSame('Staff', $this->jsonPayload($client)['user']['rank']['name']);
        self::assertSame($catalogue['staff_rank_id'], (int) $this->connection()->fetchOne('SELECT rank_id FROM users WHERE discord_id = ?', ['42']));

        $client->request('PATCH', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'rank_id' => $catalogue['rank_id'],
            'role_id' => $catalogue['second_role_id'],
            'element_ids' => [$catalogue['second_element_id']],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $payload = $this->jsonPayload($client);

        self::assertSame('Novice', $payload['user']['rank']['name']);
        self::assertSame('Oracle', $payload['user']['role']['name']);
        self::assertSame([[
            'id' => $catalogue['second_element_id'],
            'name' => 'Lune',
        ]], $payload['user']['elements']);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM users_elements WHERE element_id = ?', [$catalogue['second_element_id']]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM users_elements WHERE element_id = ?', [$catalogue['element_id']]));
    }

    public function testStaffRankCanBeAProgressionTierAndIsAShortcut(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();
        $rankIds = [$catalogue['rank_id'], $catalogue['staff_rank_id']];
        for ($tier = 3; $tier <= 5; ++$tier) {
            $this->connection()->insert('ranks', [
                'server_id' => $catalogue['server_id'],
                'discord_id' => 'rank-tier-'.$tier,
                'name' => $tier.'★',
                'percentage' => 0,
                'bye_title' => null,
                'is_staff' => 0,
                'created_at' => '2026-07-06 10:00:00',
                'updated_at' => '2026-07-06 10:00:00',
            ]);
            $rankIds[] = (int) $this->connection()->lastInsertId();
        }
        $this->connection()->update('discord_servers', ['progression_settings' => json_encode([
            'rank_ids' => $rankIds,
            'thresholds' => [10, 10, 100, 100],
            'quarter_percentages' => [20, 40, 60, 80],
            'constellation_threshold' => 1000,
            'message_xp' => 7,
            'voice_xp' => 15,
            'voice_interval_minutes' => 5,
            'message_channel_ids' => ['111'],
            'voice_channel_ids' => ['222'],
        ], JSON_THROW_ON_ERROR)], ['id' => $catalogue['server_id']]);

        $token = $this->requestAccessToken($client);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'];
        $ensureStaff = function () use ($client, $headers): array {
            $client->request('PUT', '/api/discord-servers/123456789/users/42', server: $headers, content: '{"staff":true}');
            self::assertResponseIsSuccessful();

            return $this->jsonPayload($client)['user'];
        };
        $rankOf = fn (): int => (int) $this->connection()->fetchOne('SELECT rank_id FROM users WHERE discord_id = ?', ['42']);

        $ensureStaff();
        self::assertSame($catalogue['staff_rank_id'], $rankOf());
        self::assertSame(
            ['type' => 'staff_shortcut', 'previous_value' => 0, 'new_value' => 2],
            $this->connection()->fetchAssociative('SELECT type, previous_value, new_value FROM progression_events'),
        );

        // Le membre staff gagne de l'XP et dépasse son palier.
        foreach ([1, 2] as $message) {
            $client->request('POST', '/api/discord-servers/123456789/users/42/xp', server: $headers, content: '{"source":"message","channel_id":"111"}');
            self::assertResponseIsSuccessful();
        }
        self::assertSame($rankIds[2], $rankOf());

        // La réconciliation au démarrage ne le fait pas redescendre.
        $ensureStaff();
        self::assertSame($rankIds[2], $rankOf());
        self::assertSame(1, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM progression_events WHERE type = 'staff_shortcut'"));
    }

    public function testEnsureWithTheSameElementsIsIdempotent(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();
        $token = $this->requestAccessToken($client);
        $payload = json_encode([
            'element_ids' => [$catalogue['element_id'], $catalogue['second_element_id']],
        ], JSON_THROW_ON_ERROR);

        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload);

        self::assertResponseIsSuccessful();
        self::assertSame(2, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM users_elements relation INNER JOIN users user ON user.id = relation.user_id WHERE user.discord_id = ?',
            ['42'],
        ));
    }

    public function testBotCanUpsertRuntimeUserStats(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();

        $token = $this->requestAccessToken($client);
        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $client->request('PUT', '/api/discord-servers/123456789/users/42/stats', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'stats' => [
                ['id' => $catalogue['force_stat_id'], 'value' => 12],
                ['id' => $catalogue['aura_stat_id'], 'value' => 7],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        self::assertSame([
            ['id' => $catalogue['aura_stat_id'], 'name' => 'Aura', 'value' => 7],
            ['id' => $catalogue['force_stat_id'], 'name' => 'Force', 'value' => 12],
        ], $this->jsonPayload($client)['user']['stats']);

        $userId = (int) $this->connection()->fetchOne('SELECT id FROM users WHERE discord_id = ?', ['42']);
        self::assertSame(12, (int) $this->connection()->fetchOne('SELECT value FROM user_stats WHERE user_id = ? AND stat_id = ?', [$userId, $catalogue['force_stat_id']]));
        self::assertSame(7, (int) $this->connection()->fetchOne('SELECT value FROM user_stats WHERE user_id = ? AND stat_id = ?', [$userId, $catalogue['aura_stat_id']]));
    }

    public function testStatsPayloadRejectsDuplicateStatIdsBeforePersisting(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();
        $token = $this->requestAccessToken($client);

        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['initialize_stats' => false], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $client->request('PUT', '/api/discord-servers/123456789/users/42/stats', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'stats' => [
                ['id' => $catalogue['force_stat_id'], 'value' => 12],
                ['id' => $catalogue['force_stat_id'], 'value' => 13],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertJsonPayloadContains(['error' => 'invalid_payload']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM user_stats'));
    }

    public function testXpGrantsAreRecordedInTheProgressionJournal(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();
        $rankIds = [$catalogue['rank_id']];
        for ($tier = 2; $tier <= 5; ++$tier) {
            $this->connection()->insert('ranks', [
                'server_id' => $catalogue['server_id'],
                'discord_id' => 'rank-tier-'.$tier,
                'name' => $tier.'★',
                'percentage' => 0,
                'bye_title' => null,
                'is_staff' => 0,
                'created_at' => '2026-07-06 10:00:00',
                'updated_at' => '2026-07-06 10:00:00',
            ]);
            $rankIds[] = (int) $this->connection()->lastInsertId();
        }
        $this->connection()->update('discord_servers', ['progression_settings' => json_encode([
            'rank_ids' => $rankIds,
            'thresholds' => [10, 100, 100, 100],
            'quarter_percentages' => [20, 40, 60, 80],
            'constellation_threshold' => 1000,
            'message_xp' => 7,
            'voice_xp' => 15,
            'voice_interval_minutes' => 5,
            'message_channel_ids' => ['111'],
            'voice_channel_ids' => ['222'],
            'role_xp_bonuses' => [
                ['role_id' => '333', 'bonus_cents' => 275],
                ['role_id' => '444', 'bonus_cents' => 25],
            ],
        ], JSON_THROW_ON_ERROR)], ['id' => $catalogue['server_id']]);

        $token = $this->requestAccessToken($client);
        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $awardXp = function (array $payload) use ($client, $token): array {
            $client->request('POST', '/api/discord-servers/123456789/users/42/xp', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
            ], content: json_encode($payload, JSON_THROW_ON_ERROR));

            return $this->jsonPayload($client);
        };
        foreach ([['message', '111'], ['voice', '222']] as [$source, $channelId]) {
            $awardXp(['source' => $source, 'channel_id' => $channelId]);
            self::assertResponseIsSuccessful();
        }

        $userId = (int) $this->connection()->fetchOne('SELECT id FROM users WHERE discord_id = ?', ['42']);
        $journal = fn (): array => array_map(static fn (array $row): array => [
            'type' => $row['type'],
            'tier' => (int) $row['tier'],
            'previous_value' => (int) $row['previous_value'],
            'new_value' => (int) $row['new_value'],
            'rank_id' => null === $row['rank_id'] ? null : (int) $row['rank_id'],
            'rank_name' => $row['rank_name'],
        ], $this->connection()->fetchAllAssociative('SELECT type, tier, previous_value, new_value, rank_id, rank_name FROM progression_events WHERE user_id = ? ORDER BY id', [$userId]));
        self::assertSame([
            ['type' => 'quarter', 'tier' => 1, 'previous_value' => 0, 'new_value' => 3, 'rank_id' => $rankIds[0], 'rank_name' => 'Novice'],
            ['type' => 'quarter', 'tier' => 1, 'previous_value' => 3, 'new_value' => 4, 'rank_id' => $rankIds[0], 'rank_name' => 'Novice'],
            ['type' => 'rank', 'tier' => 2, 'previous_value' => 1, 'new_value' => 2, 'rank_id' => $rankIds[1], 'rank_name' => '2★'],
        ], $journal());
        self::assertSame(100, (int) $this->connection()->fetchOne('SELECT value FROM user_stats WHERE user_id = ? AND stat_id = ?', [$userId, $catalogue['force_stat_id']]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT value FROM user_stats WHERE user_id = ? AND stat_id = ?', [$userId, $catalogue['aura_stat_id']]));

        $daily = function () use ($userId): array {
            $row = $this->connection()->fetchAssociative(
                'SELECT server_id, message_xp, voice_xp, voice_minutes FROM user_daily_xp WHERE user_id = ?',
                [$userId],
            );
            self::assertIsArray($row);

            return array_map(intval(...), array_values($row));
        };
        self::assertSame([$catalogue['server_id'], 7, 15, 5], $daily());
        $this->connection()->update('user_daily_xp', ['voice_minutes' => 175], ['user_id' => $userId]);

        $voice = ['source' => 'voice', 'channel_id' => '222', 'boosting' => true, 'role_ids' => ['444', '333']];
        self::assertSame(79, $awardXp($voice)['progression']['gain']);
        self::assertSame(0, $awardXp($voice)['progression']['gain']);

        $message = ['source' => 'message', 'channel_id' => '111', 'boosting' => true];
        $awardXp($message + ['message_length' => 0, 'channel_message_count' => 100]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $awardXp($message + ['message_length' => 100, 'channel_message_count' => 100, 'role_ids' => ['Nom du rôle']]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame(26, $awardXp($message + ['message_length' => 100, 'channel_message_count' => 100, 'role_ids' => ['444']])['progression']['gain']);
        self::assertSame([$catalogue['server_id'], 33, 94, 180], $daily());
        $awardXp($voice + ['mention_penalty' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $penalized = $message + ['message_length' => 100, 'channel_message_count' => 100, 'role_ids' => ['444'], 'mention_penalty' => true];
        self::assertSame(13, $awardXp($penalized)['progression']['gain']);
        self::assertSame([$catalogue['server_id'], 46, 94, 180], $daily());

        // Renommer puis supprimer le rang ne doit ni bloquer la suppression ni effacer l'historique.
        $this->connection()->update('ranks', ['name' => 'Renommé'], ['id' => $rankIds[1]]);
        $this->connection()->update('discord_servers', ['progression_settings' => null], ['id' => $catalogue['server_id']]);
        $this->connection()->update('users', ['rank_id' => $catalogue['rank_id']], ['id' => $userId]);
        $this->connection()->delete('ranks', ['id' => $rankIds[1]]);
        self::assertSame(['rank_id' => null, 'rank_name' => '2★'], array_intersect_key($journal()[2], ['rank_id' => true, 'rank_name' => true]));
    }

    public function testXpGrantsKeepProgressionRecords(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();
        $rankIds = [$catalogue['rank_id']];
        for ($tier = 2; $tier <= 5; ++$tier) {
            $this->connection()->insert('ranks', [
                'server_id' => $catalogue['server_id'],
                'discord_id' => 'rank-tier-'.$tier,
                'name' => $tier.'★',
                'percentage' => 0,
                'bye_title' => null,
                'is_staff' => 0,
                'created_at' => '2026-07-06 10:00:00',
                'updated_at' => '2026-07-06 10:00:00',
            ]);
            $rankIds[] = (int) $this->connection()->lastInsertId();
        }
        $this->connection()->update('discord_servers', ['progression_settings' => json_encode([
            'rank_ids' => $rankIds,
            'thresholds' => [10, 100, 100, 100],
            'quarter_percentages' => [20, 40, 60, 80],
            'constellation_threshold' => 1000,
            'message_xp' => 7,
            'voice_xp' => 15,
            'voice_interval_minutes' => 5,
            'message_channel_ids' => ['111'],
            'voice_channel_ids' => ['222'],
        ], JSON_THROW_ON_ERROR)], ['id' => $catalogue['server_id']]);

        $token = $this->requestAccessToken($client);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'];
        foreach (['42', '43'] as $userDiscordId) {
            $client->request('PUT', '/api/discord-servers/123456789/users/'.$userDiscordId, server: $headers, content: '{}');
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }
        $awardXp = static function (string $userDiscordId, array $extra = []) use ($client, $headers): void {
            $client->request('POST', '/api/discord-servers/123456789/users/'.$userDiscordId.'/xp', server: $headers, content: json_encode(
                ['source' => 'message', 'channel_id' => '111'] + $extra,
                JSON_THROW_ON_ERROR,
            ));
        };
        $records = function () use ($client, $headers): array {
            $client->request('GET', '/api/discord-servers/123456789/progression-records', server: $headers);
            self::assertResponseIsSuccessful();

            return $this->jsonPayload($client)['records'];
        };

        foreach (['', '   ', str_repeat('a', 101), 42] as $invalidName) {
            $awardXp('42', ['display_name' => $invalidName]);
            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        }
        $awardXp('42', ['display_name' => ' Astrée ']);
        self::assertResponseIsSuccessful();
        $awardXp('42');
        self::assertResponseIsSuccessful();
        $awardXp('43', ['display_name' => 'Borée']);
        self::assertResponseIsSuccessful();

        $snapshot = $records();
        self::assertSame(array_map(static fn (ProgressionRecordCategory $category): string => $category->value, ProgressionRecordCategory::cases()), array_keys($snapshot));
        self::assertSame(
            [[1, 14, '42', 'Astrée'], [2, 7, '43', 'Borée']],
            array_map(static fn (array $record): array => [$record['position'], $record['value'], $record['user_discord_id'], $record['player_name']], $snapshot['total_xp']),
        );
        self::assertCount(1, $snapshot['rank_1_to_2']);
        self::assertSame('42', $snapshot['rank_1_to_2'][0]['user_discord_id']);
        self::assertIsInt($snapshot['rank_1_to_2'][0]['value']);
        self::assertArrayNotHasKey('daily_average_xp', $snapshot);
        self::assertSame(['42'], array_column($snapshot['first_rank_1_to_2'], 'user_discord_id'));

        // Statistiques : 14 XP pour 42 et 7 pour 43, puis 7 de plus pour 42 quarante jours plus tôt.
        $user42 = (int) $this->connection()->fetchOne('SELECT id FROM users WHERE discord_id = ?', ['42']);
        $old = new \DateTimeImmutable('-39 days', new \DateTimeZone('Europe/Paris'));
        $this->connection()->update('user_daily_xp', ['day' => $old->format('Y-m-d')], ['user_id' => $user42]);
        $awardXp('42');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/discord-servers/123456789/progression-records', server: $headers);
        self::assertSame([
            'active_members' => ['recent' => 2, 'all_time' => 2],
            'member_daily_xp' => ['recent' => 7, 'all_time' => 9],
            'server_daily_xp' => ['recent' => 0, 'all_time' => 1],
            'channels' => [['channel_id' => '111', 'xp' => 28]],
        ], $this->jsonPayload($client)['stats']);

        // Le haut-fait survit au départ du joueur.
        $this->connection()->delete('users', ['discord_id' => '43']);
        self::assertSame([2, 7, '43', 'Borée'], array_values(array_intersect_key($records()['total_xp'][1], ['position' => true, 'value' => true, 'user_discord_id' => true, 'player_name' => true])));

        // La synchronisation du serveur reconstitue le tableau depuis le journal, sans rien dégrader.
        $syncServer = static function () use ($client, $headers): void {
            $client->request('POST', '/api/discord-servers', server: $headers, content: json_encode(['discord_id' => '123456789', 'name' => 'Serveur Test'], JSON_THROW_ON_ERROR));
            self::assertResponseIsSuccessful();
        };
        $before = $records();
        $syncServer();
        self::assertSame($before, $records());

        $this->connection()->executeStatement('DELETE FROM progression_records');
        $syncServer();
        $rebuilt = $records();
        self::assertSame([[1, 21, '42']], array_map(static fn (array $record): array => [$record['position'], $record['value'], $record['user_discord_id']], $rebuilt['total_xp']));
        self::assertSame('42', $rebuilt['first_rank_1_to_2'][0]['user_discord_id']);
        self::assertSame('42', $rebuilt['rank_1_to_2'][0]['user_discord_id']);
        self::assertNull($rebuilt['total_xp'][0]['player_name']);
        $syncServer();
        self::assertSame($rebuilt, $records());
    }

    public function testVoiceXpDependsOnCompanyAndScreenSharing(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $catalogue = $this->seedRuntimeCatalogue();
        $rankIds = [$catalogue['rank_id']];
        for ($tier = 2; $tier <= 5; ++$tier) {
            $this->connection()->insert('ranks', [
                'server_id' => $catalogue['server_id'], 'discord_id' => 'rank-'.$tier, 'name' => $tier.'★',
                'percentage' => 0, 'bye_title' => null, 'is_staff' => 0,
                'created_at' => '2026-07-06 10:00:00', 'updated_at' => '2026-07-06 10:00:00',
            ]);
            $rankIds[] = (int) $this->connection()->lastInsertId();
        }
        // Réglages enregistrés avant l'ajout des gains solo et stream : les valeurs par défaut s'appliquent.
        $this->connection()->update('discord_servers', ['progression_settings' => json_encode([
            'rank_ids' => $rankIds,
            'thresholds' => [1000, 1000, 1000, 1000],
            'quarter_percentages' => [20, 40, 60, 80],
            'constellation_threshold' => 1000,
            'message_xp' => 7,
            'voice_xp' => 15,
            'voice_interval_minutes' => 5,
            'message_channel_ids' => ['111'],
            'voice_channel_ids' => ['222'],
        ], JSON_THROW_ON_ERROR)], ['id' => $catalogue['server_id']]);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->requestAccessToken($client), 'CONTENT_TYPE' => 'application/json'];
        $client->request('PUT', '/api/discord-servers/123456789/users/42', server: $headers, content: '{}');
        $award = function (array $extra) use ($client, $headers): ?int {
            $client->request('POST', '/api/discord-servers/123456789/users/42/xp', server: $headers, content: json_encode(
                $extra + ['source' => 'voice', 'channel_id' => '222', 'boosting' => false, 'role_ids' => []],
                JSON_THROW_ON_ERROR,
            ));

            return $this->jsonPayload($client)['progression']['gain'] ?? null;
        };

        self::assertSame(15, $award([]));
        self::assertSame(3, $award(['solo' => true]));
        self::assertSame(20, $award(['streaming' => true]));
        self::assertSame(8, $award(['solo' => true, 'streaming' => true]));
        // Le boost s'applique aussi au bonus de stream : (15 + 5) × 2,5.
        self::assertSame(50, $award(['boosting' => true, 'streaming' => true]));
        $award(['solo' => 'oui']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $award(['source' => 'message', 'channel_id' => '111', 'message_length' => 10, 'channel_message_count' => 0, 'solo' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    private function requestAccessToken(KernelBrowser $client): string
    {
        $client->request('POST', '/api/auth/token', server: [
            'HTTP_AUTHORIZATION' => 'Basic '.base64_encode(self::BOT_CLIENT_ID.':'.self::BOT_CLIENT_SECRET),
        ]);

        self::assertResponseIsSuccessful();

        $payload = $this->jsonPayload($client);
        self::assertIsString($payload['access_token'] ?? null);

        return $payload['access_token'];
    }

    /**
     * @return array<string, int>
     */
    private function seedRuntimeCatalogue(): array
    {
        $this->connection()->insert('discord_servers', [
            'discord_id' => '123456789',
            'name' => 'Serveur Test',
            'icon' => 'server-icon',
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $serverId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('ranks', [
            'server_id' => $serverId,
            'discord_id' => 'rank-novice',
            'name' => 'Novice',
            'percentage' => 100,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $rankId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('ranks', [
            'server_id' => $serverId,
            'discord_id' => 'rank-staff',
            'name' => 'Staff',
            'percentage' => 0,
            'bye_title' => null,
            'is_staff' => 1,
            'staff_scope_id' => $serverId,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $staffRankId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('roles', [
            'server_id' => $serverId,
            'name' => 'Comète',
            'percentage' => 100,
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🎭',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $roleId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('roles', [
            'server_id' => $serverId,
            'name' => 'Oracle',
            'percentage' => 0,
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🔮',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $secondRoleId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('elements', [
            'server_id' => $serverId,
            'name' => 'Ambre',
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🌘',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $elementId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('elements', [
            'server_id' => $serverId,
            'name' => 'Lune',
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🌙',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $secondElementId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('stats', [
            'server_id' => $serverId,
            'name' => 'Force',
        ]);
        $forceStatId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('stats', [
            'server_id' => $serverId,
            'name' => 'Aura',
        ]);
        $auraStatId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('role_stats', [
            'server_id' => $serverId,
            'role_id' => $roleId,
            'stat_id' => $forceStatId,
            'percentage' => 100,
        ]);
        $this->connection()->insert('role_stats', [
            'server_id' => $serverId,
            'role_id' => $secondRoleId,
            'stat_id' => $forceStatId,
            'percentage' => 100,
        ]);

        return [
            'server_id' => $serverId,
            'rank_id' => $rankId,
            'staff_rank_id' => $staffRankId,
            'role_id' => $roleId,
            'second_role_id' => $secondRoleId,
            'element_id' => $elementId,
            'second_element_id' => $secondElementId,
            'force_stat_id' => $forceStatId,
            'aura_stat_id' => $auraStatId,
        ];
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function assertJsonPayloadContains(array $expected): void
    {
        $this->assertArrayContains($expected, $this->jsonPayload());
    }

    /**
     * @param array<mixed> $expected
     * @param array<mixed> $actual
     */
    private function assertArrayContains(array $expected, array $actual): void
    {
        foreach ($expected as $key => $value) {
            self::assertArrayHasKey($key, $actual);
            if (\is_array($value)) {
                self::assertIsArray($actual[$key]);
                $this->assertArrayContains($value, $actual[$key]);

                continue;
            }

            self::assertSame($value, $actual[$key]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonPayload(?KernelBrowser $client = null): array
    {
        $response = ($client ?? self::getClient())->getResponse();
        $content = $response->getContent();
        self::assertIsString($content);

        $payload = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }
}
