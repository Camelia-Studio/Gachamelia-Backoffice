<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Discord\DiscordApiClientInterface;
use App\Discord\DiscordGuildResourcesClientInterface;
use App\Discord\DiscordGuildResourcesProviderInterface;
use App\Tests\Support\DatabaseResetter;
use App\Tests\Support\BackofficeCsrfRequest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class DiscordBackofficeControllerTest extends WebTestCase
{
    use BackofficeCsrfRequest;
    use DatabaseResetter;

    public function testBackofficeMutationsRequireCsrfToken(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $client->request('POST', '/app/serveurs/admin/catalogue/stats', [
            'name' => 'Éther',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM stats'));
    }

    public function testLogoutRequiresCsrfToken(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $client->request('POST', '/deconnexion');

        self::assertResponseStatusCodeSame(403);
    }

    public function testBackofficeDashboardRedirectsAnonymousUserToDiscordLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', '/app');

        self::assertResponseRedirects('/connexion/discord');
    }

    public function testDiscordLoginStartsOauthFlowWithGuildScopesAndState(): void
    {
        $client = self::createClient();

        $client->request('GET', '/connexion/discord');

        self::assertResponseRedirects();
        $location = $client->getResponse()->headers->get('Location') ?? '';

        self::assertStringStartsWith('https://discord.com/oauth2/authorize?', $location);
        self::assertStringContainsString('client_id=test-discord-client', $location);
        self::assertStringContainsString('redirect_uri=http%3A%2F%2Flocalhost%2Fconnexion%2Fdiscord%2Fretour', $location);
        self::assertStringContainsString('response_type=code', $location);
        self::assertStringContainsString('scope=identify+guilds', $location);
        self::assertStringContainsString('state=', $location);
    }

    public function testDiscordLoginDeducesCallbackFromSubdirectoryRequest(): void
    {
        $client = self::createClient();

        $client->request('GET', 'https://example.test/gachamelia/connexion/discord', server: [
            'SCRIPT_FILENAME' => '/var/www/gachamelia/index.php',
            'SCRIPT_NAME' => '/gachamelia/index.php',
            'PHP_SELF' => '/gachamelia/index.php',
        ]);

        self::assertResponseRedirects();
        $queryString = parse_url($client->getResponse()->headers->get('Location') ?? '', PHP_URL_QUERY);
        parse_str(\is_string($queryString) ? $queryString : '', $query);

        self::assertSame('https://example.test/gachamelia/connexion/discord/retour', $query['redirect_uri'] ?? null);
    }

    public function testDiscordCallbackRejectsInvalidState(): void
    {
        $client = self::createClient();

        $client->request('GET', '/connexion/discord/retour?code=test-code&state=bad-state');

        self::assertResponseRedirects('/');
    }

    public function testDiscordCallbackPersistsUserMembershipsFromKnownServersWithoutBotTokenCall(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDatabase();
        $this->seedKnownDiscordServer('admin', 'Ancien nom', 'old-icon');
        $this->seedKnownDiscordServer('member', 'Serveur Membre', null);
        $this->seedKnownDiscordServer('known-without-user', 'Serveur Absent', null);

        $fakeDiscordApiClient = new FakeDiscordApiClient();
        self::getContainer()->set(DiscordApiClientInterface::class, $fakeDiscordApiClient);

        $client->request('GET', '/connexion/discord');
        $location = $client->getResponse()->headers->get('Location') ?? '';
        $queryString = parse_url($location, PHP_URL_QUERY);
        parse_str(\is_string($queryString) ? $queryString : '', $query);

        self::assertIsString($query['state'] ?? null);

        $client->request('GET', '/connexion/discord/retour?code=valid-code&state='.$query['state']);

        self::assertResponseRedirects('/app');
        self::assertSame('http://localhost/connexion/discord/retour', $fakeDiscordApiClient->redirectUri);

        $user = $this->connection()->fetchAssociative('SELECT discord_id, username, global_name, avatar FROM discord_users WHERE discord_id = ?', ['42']);
        self::assertSame([
            'discord_id' => '42',
            'username' => 'melaine',
            'global_name' => 'Melaine',
            'avatar' => 'avatar-hash',
        ], $user);

        $memberships = $this->connection()->fetchAllAssociative(
            <<<'SQL'
                    SELECT ds.discord_id, ds.name, ds.icon, dsm.owner, dsm.permissions, dsm.can_manage_configuration
                    FROM discord_server_members dsm
                    INNER JOIN discord_servers ds ON ds.id = dsm.server_id
                    INNER JOIN discord_users du ON du.id = dsm.user_id
                    WHERE du.discord_id = ?
                    ORDER BY ds.discord_id
                SQL,
            ['42'],
        );

        self::assertSame([
            [
                'discord_id' => 'admin',
                'name' => 'Serveur Admin',
                'icon' => 'fresh-icon',
                'owner' => 0,
                'permissions' => '8',
                'can_manage_configuration' => 1,
            ],
            [
                'discord_id' => 'member',
                'name' => 'Serveur Membre',
                'icon' => null,
                'owner' => 0,
                'permissions' => '0',
                'can_manage_configuration' => 0,
            ],
        ], $memberships);

        $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="backoffice-dashboard"]', 'Serveur Admin');
        self::assertSelectorTextContains('[data-testid="backoffice-dashboard"]', 'Serveur Membre');
        self::assertSelectorTextNotContains('[data-testid="backoffice-dashboard"]', 'Serveur Sans Bot');
        self::assertSelectorTextNotContains('[data-testid="backoffice-dashboard"]', 'Serveur Absent');
    }

    public function testDiscordCallbackRefreshesInactiveServerMetadataWithoutReactivatingIt(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDatabase();
        $this->seedKnownDiscordServer('admin', 'Ancien nom', 'old-icon');
        $this->connection()->update('discord_servers', [
            'active' => 0,
            'inactive_at' => '2026-07-26 12:00:00',
        ], ['discord_id' => 'admin']);

        self::getContainer()->set(DiscordApiClientInterface::class, new FakeDiscordApiClient());

        $client->request('GET', '/connexion/discord');
        $location = $client->getResponse()->headers->get('Location') ?? '';
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertIsString($query['state'] ?? null);

        $client->request('GET', '/connexion/discord/retour?code=valid-code&state='.$query['state']);

        self::assertResponseRedirects('/app');
        self::assertSame([
            'name' => 'Serveur Admin',
            'icon' => 'fresh-icon',
            'active' => 0,
            'inactive_at' => '2026-07-26 12:00:00',
        ], $this->connection()->fetchAssociative(
            'SELECT name, icon, active, inactive_at FROM discord_servers WHERE discord_id = ?',
            ['admin'],
        ));
    }

    public function testDashboardListsDatabaseServersAndRoleSpecificLinks(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $crawler = $client->request('GET', '/app');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="backoffice-dashboard"]', 'Serveur Admin');
        self::assertSelectorTextContains('[data-testid="backoffice-dashboard"]', 'Serveur Membre');
        self::assertSelectorExists('[data-testid="guild-admin"] img[alt="Logo Serveur Admin"][src="https://cdn.discordapp.com/icons/admin/static-icon-hash.webp?size=64"]');
        self::assertSelectorExists('[data-testid="guild-member"] [data-testid="guild-icon-fallback"]');
        self::assertSelectorExists('[data-testid="guild-admin"] a[href="/app/serveurs/admin/configuration"]');
        self::assertSelectorExists('[data-testid="guild-admin"] a[href="/app/serveurs/admin/fiche-personnage"]');
        self::assertSelectorNotExists('[data-testid="guild-member"] a[href="/app/serveurs/member/configuration"]');
        self::assertSelectorExists('[data-testid="guild-member"] a[href="/app/serveurs/member/fiche-personnage"]');
        self::assertStringContainsString(
            'bo-btn',
            $crawler->filter('form[action="/deconnexion"] button[type="submit"]')->attr('class') ?? '',
        );
    }

    public function testConfigurationRootDisplaysModuleCardsAndRequiresAdministratorAccess(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $crawler = $client->request('GET', '/app/serveurs/admin/configuration');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Configuration du serveur');
        self::assertSelectorTextContains('body', 'Serveur Admin');
        self::assertSelectorExists('[data-testid="server-configuration"] img[alt="Logo Serveur Admin"][src="https://cdn.discordapp.com/icons/admin/static-icon-hash.webp?size=64"]');
        self::assertSelectorExists('[data-testid="configuration-nav-overview"][aria-current="page"]');
        self::assertSelectorExists('[data-testid="catalog-validation"][data-ready="false"]');
        self::assertSelectorExists('[data-testid="configuration-overview"]');
        self::assertStringContainsString('bo-card-grid', $crawler->filter('[data-testid="configuration-overview"] > div')->attr('class') ?? '');
        self::assertSelectorExists('[data-testid="configuration-overview-card-settings"] a[href="/app/serveurs/admin/configuration/settings"]');
        self::assertStringContainsString('bo-template-card--large', $crawler->filter('[data-testid="configuration-overview-card-ranks"]')->attr('class') ?? '');
        self::assertSelectorExists('[data-testid="configuration-overview-card-ranks"] a[href="/app/serveurs/admin/configuration/ranks"]');
        self::assertSelectorExists('[data-testid="configuration-overview-card-roles"] a[href="/app/serveurs/admin/configuration/roles"]');
        self::assertSelectorExists('[data-testid="configuration-overview-card-stats"] a[href="/app/serveurs/admin/configuration/stats"]');
        self::assertSelectorExists('[data-testid="configuration-overview-card-elements"] a[href="/app/serveurs/admin/configuration/elements"]');
        self::assertSelectorExists('[data-testid="configuration-overview-card-role-stats"] a[href="/app/serveurs/admin/configuration/role-stats"]');
        self::assertSelectorExists('[data-testid="configuration-overview-card-welcome-messages"] a[href="/app/serveurs/admin/configuration/welcome-messages"]');
        self::assertSelectorExists('[data-testid="configuration-overview-card-bye-messages"] a[href="/app/serveurs/admin/configuration/bye-messages"]');

        $client->request('GET', '/app/serveurs/member/configuration');

        self::assertResponseStatusCodeSame(403);
    }

    public function testInactiveServerRemainsVisibleAndConfigurationIsReadOnly(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);
        $this->connection()->update('discord_servers', [
            'active' => 0,
            'inactive_at' => '2026-07-22 10:00:00',
        ], ['discord_id' => 'admin']);

        $client->request('GET', '/app');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="active-guilds"] [data-testid="guild-member"]');
        self::assertSelectorExists('[data-testid="inactive-guilds"] [data-testid="guild-admin"]');

        $client->request('GET', '/app/serveurs/admin/configuration');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="inactive-server-notice"]');
        self::assertSelectorExists('fieldset[data-testid="configuration-read-only"][disabled]');

        $this->post($client, '/app/serveurs/admin/catalogue/stats', ['name' => 'Interdite']);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM stats'));
    }

    public function testConfigurationSectionPagesDisplayDedicatedServerCatalogRows(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $adminServerId = $this->serverDatabaseId('admin');
        $otherServerId = $this->serverDatabaseId('unrelated');

        $this->connection()->insert('ranks', [
            'server_id' => $adminServerId,
            'discord_id' => 'rank-admin',
            'name' => 'Novice',
            'percentage' => 30,
            'bye_title' => 'Novice sortant',
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $this->connection()->insert('roles', [
            'server_id' => $adminServerId,
            'name' => 'Guerrier',
            'percentage' => 45,
            'emoji_source' => 'server',
            'emoji_id' => '123456789012345678',
            'emoji_name' => 'guerrier',
            'emoji_animated' => 0,
            'emoji_unicode' => null,
        ]);
        $this->connection()->insert('stats', [
            'server_id' => $adminServerId,
            'name' => 'Force',
        ]);
        $this->connection()->insert('elements', [
            'server_id' => $adminServerId,
            'name' => 'Feu',
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🔥',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $this->connection()->insert('discord_emojis', [
            'server_id' => $adminServerId,
            'cache_key' => 'server:admin',
            'source' => 'server',
            'discord_id' => '246801357924680135',
            'name' => 'ambre',
            'animated' => 0,
            'available' => 1,
            'last_seen_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $this->connection()->insert('discord_emojis', [
            'server_id' => null,
            'cache_key' => 'application',
            'source' => 'bot',
            'discord_id' => '135792468013579246',
            'name' => 'gachamelia',
            'animated' => 1,
            'available' => 1,
            'last_seen_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $this->connection()->insert('stats', [
            'server_id' => $otherServerId,
            'name' => 'Hors serveur',
        ]);

        $client->request('GET', '/app/serveurs/admin/configuration/ranks');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="configuration-nav-overview"][href="/app/serveurs/admin/configuration"]');
        self::assertSelectorExists('[data-testid="configuration-nav-settings"][href="/app/serveurs/admin/configuration/settings"]');
        self::assertSelectorExists('[data-testid="configuration-nav-ranks"][aria-current="page"]');
        self::assertSelectorExists('[data-testid="configuration-nav-roles"][href="/app/serveurs/admin/configuration/roles"]');
        self::assertSelectorExists('[data-testid="configuration-nav-stats"][href="/app/serveurs/admin/configuration/stats"]');
        self::assertSelectorExists('[data-testid="configuration-nav-elements"][href="/app/serveurs/admin/configuration/elements"]');
        self::assertSelectorExists('[data-testid="configuration-nav-role-stats"][href="/app/serveurs/admin/configuration/role-stats"]');
        self::assertSelectorExists('[data-testid="configuration-nav-welcome-messages"][href="/app/serveurs/admin/configuration/welcome-messages"]');
        self::assertSelectorExists('[data-testid="configuration-nav-bye-messages"][href="/app/serveurs/admin/configuration/bye-messages"]');
        self::assertSelectorExists('[data-testid="catalog-create-panel"]');
        self::assertSelectorExists('[data-testid="catalog-list-panel"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Novice');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Titre du message de départ');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Titre de départ');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Probabilités de stats');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Messages d’arrivée');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Force');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Guerrier');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Feu');
        self::assertSelectorTextNotContains('[data-testid="server-configuration"]', 'Hors serveur');

        $client->request('GET', '/app/serveurs/admin/configuration/roles');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="configuration-nav-roles"][aria-current="page"]');
        self::assertSelectorExists('[data-catalog-new-row][data-emoji-picker]');
        self::assertSelectorExists('[data-catalog-new-row] input[data-row-field="emoji_source"][type="hidden"][data-emoji-field="source"]');
        self::assertSelectorExists('[data-catalog-new-row] input[data-row-field="emoji"][type="hidden"][data-emoji-field="value"]');
        self::assertSelectorNotExists('[data-catalog-new-row] input[data-row-field="emoji"]:not([type="hidden"])');
        self::assertSelectorExists('[data-testid="emoji-picker-option-server-246801357924680135"]');
        self::assertSelectorExists('[data-testid="emoji-picker-option-bot-135792468013579246"]');
        self::assertSelectorExists('[data-catalog-new-row] [data-testid="emoji-preview"] img[data-emoji-image]');
        self::assertSelectorExists('[data-testid="catalog-list-panel"]');
        self::assertSelectorExists('[data-testid="role-card"] img[alt="Emoji du rôle Guerrier"][src="https://cdn.discordapp.com/emojis/123456789012345678.webp?size=64&quality=lossless"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Guerrier');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Emoji serveur');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', '<:guerrier:123456789012345678>');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Novice');

        $client->request('GET', '/app/serveurs/admin/configuration/stats');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="configuration-nav-stats"][aria-current="page"]');
        self::assertSelectorExists('[data-testid="catalog-create-panel"]');
        self::assertSelectorExists('[data-testid="catalog-list-panel"] [data-testid="stat-card"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Force');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Feu');

        $client->request('GET', '/app/serveurs/admin/configuration/elements');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="configuration-nav-elements"][aria-current="page"]');
        self::assertSelectorExists('[data-catalog-new-row][data-emoji-picker]');
        self::assertSelectorExists('[data-catalog-new-row] input[data-row-field="emoji"][type="hidden"][data-emoji-field="value"]');
        self::assertSelectorNotExists('[data-catalog-new-row] input[data-row-field="emoji"]:not([type="hidden"])');
        self::assertSelectorExists('[data-testid="catalog-list-panel"] [data-testid="element-card"]');
        self::assertSelectorTextContains('[data-testid="element-card"]', '🔥');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Feu');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Force');
    }

    public function testAdministratorCanSelectDiscordRoleWhenManagingRanks(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);
        self::getContainer()->set(DiscordGuildResourcesProviderInterface::class, new FakeDiscordGuildResourcesProvider(
            [],
            [
                ['id' => '777777777777777777', 'name' => 'Comète', 'label' => '@Comète', 'position' => 9, 'managed' => false],
                ['id' => '888888888888888888', 'name' => 'Staff', 'label' => '@Staff', 'position' => 8, 'managed' => false],
            ],
        ));

        $adminServerId = $this->serverDatabaseId('admin');
        $this->connection()->insert('ranks', [
            'server_id' => $adminServerId,
            'discord_id' => '777777777777777777',
            'name' => 'Comète de l’Aube',
            'percentage' => 30,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $rankId = (int) $this->connection()->lastInsertId();

        $client->request('GET', '/app/serveurs/admin/configuration/ranks');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-catalog-new-row] select[data-row-field="discord_id"] option[value="777777777777777777"]');
        self::assertSelectorExists('form[action="/app/serveurs/admin/catalogue/ranks/'.$rankId.'"] select[name="discord_id"] option[value="777777777777777777"][selected]');
        self::assertSelectorTextContains('[data-testid="rank-card"]', '@Comète');
    }

    public function testDedicatedRankRelationPagesAreAvailableFromSidebarAndEditable(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $adminServerId = $this->serverDatabaseId('admin');
        $otherServerId = $this->serverDatabaseId('unrelated');

        $this->connection()->insert('ranks', [
            'server_id' => $adminServerId,
            'discord_id' => 'rank-admin',
            'name' => 'Novice',
            'percentage' => 30,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $rankId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('ranks', [
            'server_id' => $otherServerId,
            'discord_id' => 'rank-other',
            'name' => 'Rang externe',
            'percentage' => 100,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $this->connection()->insert('roles', [
            'server_id' => $adminServerId,
            'name' => 'Guerrier',
            'percentage' => 100,
            'emoji_source' => 'unicode',
            'emoji_unicode' => '⚔️',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $roleId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('roles', [
            'server_id' => $otherServerId,
            'name' => 'Rôle externe',
            'percentage' => 100,
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🌒',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $otherRoleId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('stats', [
            'server_id' => $adminServerId,
            'name' => 'Force',
        ]);
        $statId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('stats', [
            'server_id' => $otherServerId,
            'name' => 'Stat externe',
        ]);
        $otherStatId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('role_stats', [
            'server_id' => $adminServerId,
            'role_id' => $roleId,
            'stat_id' => $statId,
            'percentage' => 70,
        ]);
        $this->connection()->insert('role_stats', [
            'server_id' => $otherServerId,
            'role_id' => $otherRoleId,
            'stat_id' => $otherStatId,
            'percentage' => 99,
        ]);

        $this->connection()->insert('welcome_messages', [
            'server_id' => $adminServerId,
            'rank_id' => $rankId,
            'message' => 'Bienvenue parmi nous.',
        ]);
        $welcomeMessageId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('bye_messages', [
            'server_id' => $adminServerId,
            'rank_id' => $rankId,
            'message' => 'À bientôt.',
        ]);
        $byeMessageId = (int) $this->connection()->lastInsertId();

        $client->request('GET', '/app/serveurs/admin/configuration/role-stats');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="configuration-nav-role-stats"][aria-current="page"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Guerrier');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Force');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', '70 %');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Rôle externe');
        self::assertSelectorTextNotContains('[data-testid="configuration-panel"]', 'Stat externe');

        $client->request('GET', '/app/serveurs/admin/configuration/welcome-messages');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="configuration-nav-welcome-messages"][aria-current="page"]');
        self::assertSelectorExists('form[action="/app/serveurs/admin/catalogue/welcome-messages/'.$welcomeMessageId.'"] textarea[name="message"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Bienvenue parmi nous.');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Novice');

        $client->request('GET', '/app/serveurs/admin/configuration/bye-messages');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="configuration-nav-bye-messages"][aria-current="page"]');
        self::assertSelectorExists('form[action="/app/serveurs/admin/catalogue/bye-messages/'.$byeMessageId.'"] textarea[name="message"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'À bientôt.');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Novice');
    }

    public function testAdministratorCanDisplayAndUpdateServerSettings(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);
        self::getContainer()->set(DiscordGuildResourcesProviderInterface::class, new FakeDiscordGuildResourcesProvider(
            [
                ['id' => '111111111111111111', 'name' => 'bienvenue', 'label' => '#bienvenue', 'type' => 0],
                ['id' => '555555555555555555', 'name' => 'départs', 'label' => '#départs', 'type' => 0],
            ],
            [
                ['id' => '333333333333333333', 'name' => 'Staff', 'label' => '@Staff', 'position' => 8, 'managed' => false],
                ['id' => '666666666666666666', 'name' => 'Modération', 'label' => '@Modération', 'position' => 6, 'managed' => false],
            ],
        ));

        $this->connection()->update('discord_servers', [
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => null,
            'staff_role_id' => '333333333333333333',
        ], [
            'discord_id' => 'admin',
        ]);

        $client->request('GET', '/app/serveurs/admin/configuration/settings');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="configuration-nav-settings"][aria-current="page"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Canaux et rôle staff');
        self::assertSelectorExists('form[action="/app/serveurs/admin/configuration/settings"] select[name="welcome_channel_id"] option[value="111111111111111111"][selected]');
        self::assertSelectorExists('form[action="/app/serveurs/admin/configuration/settings"] select[name="bye_channel_id"] option[value=""][selected]');
        self::assertSelectorExists('form[action="/app/serveurs/admin/configuration/settings"] select[name="staff_role_id"] option[value="333333333333333333"][selected]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', '#bienvenue');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', '@Staff');
        self::assertSelectorNotExists('form[action="/app/serveurs/admin/configuration/settings"] input[name="quick_leave_filter_enabled"][checked]');
        self::assertSelectorExists('form[action="/app/serveurs/admin/configuration/settings"] input[name="quick_leave_delay_minutes"][value="10"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Désactivé');

        $this->post($client, '/app/serveurs/admin/configuration/settings', [
            'welcome_channel_id' => '444444444444444444',
            'bye_channel_id' => '555555555555555555',
            'staff_role_id' => '666666666666666666',
            'public_channel_role_id' => '777777777777777777',
            'quick_leave_filter_enabled' => '1',
            'quick_leave_delay_minutes' => '7',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/settings');
        self::assertSame([
            'welcome_channel_id' => '444444444444444444',
            'bye_channel_id' => '555555555555555555',
            'staff_role_id' => '666666666666666666',
            'quick_leave_filter_enabled' => 1,
            'quick_leave_delay_minutes' => 7,
        ], $this->connection()->fetchAssociative(
            'SELECT welcome_channel_id, bye_channel_id, staff_role_id, quick_leave_filter_enabled, quick_leave_delay_minutes FROM discord_servers WHERE discord_id = ?',
            ['admin'],
        ));

        self::assertSame('777777777777777777', $this->connection()->fetchOne(
            "SELECT public_channel_role_id FROM discord_servers WHERE discord_id = 'admin'",
        ));

        $client->request('GET', '/app/serveurs/admin/configuration/settings');
        self::assertSelectorExists('form[action="/app/serveurs/admin/configuration/settings"] input[name="quick_leave_filter_enabled"][checked]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Ignorés (délai de 7 min)');

        // Case décochée et délai hors bornes : filtre coupé, délai ramené à la borne.
        $this->post($client, '/app/serveurs/admin/configuration/settings', [
            'welcome_channel_id' => '444444444444444444',
            'bye_channel_id' => '555555555555555555',
            'staff_role_id' => '666666666666666666',
            'quick_leave_delay_minutes' => '500',
        ]);

        self::assertSame([
            'quick_leave_filter_enabled' => 0,
            'quick_leave_delay_minutes' => 60,
        ], $this->connection()->fetchAssociative(
            'SELECT quick_leave_filter_enabled, quick_leave_delay_minutes FROM discord_servers WHERE discord_id = ?',
            ['admin'],
        ));
    }

    public function testAdministratorCanKeepManualSettingsWhenDiscordResourcesAreUnavailable(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);
        self::getContainer()->set(DiscordGuildResourcesProviderInterface::class, new FakeDiscordGuildResourcesProvider([], []));

        $this->connection()->update('discord_servers', [
            'welcome_channel_id' => '111111111111111111',
            'bye_channel_id' => '222222222222222222',
            'staff_role_id' => '333333333333333333',
        ], [
            'discord_id' => 'admin',
        ]);

        $client->request('GET', '/app/serveurs/admin/configuration/settings');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/app/serveurs/admin/configuration/settings"] input[name="welcome_channel_id"][value="111111111111111111"]');
        self::assertSelectorExists('form[action="/app/serveurs/admin/configuration/settings"] input[name="bye_channel_id"][value="222222222222222222"]');
        self::assertSelectorExists('form[action="/app/serveurs/admin/configuration/settings"] input[name="staff_role_id"][value="333333333333333333"]');
        self::assertSelectorTextContains('[data-testid="configuration-panel"]', 'Ressources Discord temporairement indisponibles');
    }

    public function testAdministratorCanConfigureXpChannelsWithoutFiveRanks(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);
        self::getContainer()->set(DiscordGuildResourcesProviderInterface::class, new FakeDiscordGuildResourcesProvider(
            [
                ['id' => '111111111111111111', 'name' => 'discussion', 'label' => '#discussion', 'type' => 0],
                ['id' => '222222222222222222', 'name' => 'vocal', 'label' => '🔊 vocal', 'type' => 2],
            ],
            [],
        ));

        $client->request('GET', '/app/serveurs/admin/configuration/progression');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="message_channel_ids[]"][value="111111111111111111"]');
        self::assertSelectorExists('input[name="voice_channel_ids[]"][value="222222222222222222"]');
        self::assertSelectorExists('input[name="excluded_message_prefixes"]');

        $this->post($client, '/app/serveurs/admin/progression/salons', [
            'message_channel_ids' => ['111111111111111111'],
            'voice_channel_ids' => ['222222222222222222'],
            'excluded_message_prefixes' => '!   ? !',
        ]);
        self::assertResponseRedirects('/app/serveurs/admin/configuration/progression');
        $stored = json_decode((string) $this->connection()->fetchOne('SELECT progression_settings FROM discord_servers WHERE discord_id = ?', ['admin']), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['111111111111111111'], $stored['message_channel_ids']);
        self::assertSame(['222222222222222222'], $stored['voice_channel_ids']);
        self::assertSame(['!', '?'], $stored['excluded_message_prefixes']);
    }

    public function testAdministratorCanConfigureAnyDiscordRolesAndBonusAmounts(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);
        $roleId = '333333333333333333';
        self::getContainer()->set(DiscordGuildResourcesProviderInterface::class, new FakeDiscordGuildResourcesProvider([], [
            ['id' => $roleId, 'name' => 'Club des mécènes', 'label' => '@Club des mécènes', 'position' => 5, 'managed' => true],
        ]));

        $page = '/app/serveurs/admin/configuration/progression';
        $route = '/app/serveurs/admin/progression/bonus';
        $client->request('GET', $page);
        self::assertSelectorTextContains('#bonus-roles', 'Bonus d’XP par rôle Discord');
        self::assertSelectorExists(\sprintf('select[name="role_id"] option[value="%s"]', $roleId));

        $this->post($client, $route, ['role_id' => $roleId, 'bonus' => '0,25']);
        self::assertResponseRedirects($page.'#bonus-roles');
        $client->followRedirect();
        self::assertSelectorExists('input[name="bonus"][value="0,25"]');
        self::assertSelectorTextContains('section[aria-labelledby="bonus-roles"] .bo-progression-step label', 'Bonus pour @Club des mécènes');

        $this->post($client, $route, ['role_id' => $roleId, 'bonus' => '3.50']);
        $this->post($client, $route, ['role_id' => $roleId, 'bonus' => '3,555']);
        foreach (['444', '555', '666', '777'] as $extraRole) {
            $this->post($client, $route, ['role_id' => $extraRole, 'bonus' => '0,50']);
            self::assertResponseRedirects($page.'#bonus-roles');
        }

        $this->post($client, '/app/serveurs/admin/progression/salons', ['excluded_message_prefixes' => '!']);
        $stored = fn (): array => json_decode((string) $this->connection()->fetchOne(
            'SELECT progression_settings FROM discord_servers WHERE discord_id = ?',
            ['admin'],
        ), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(5, $stored()['role_xp_bonuses']);
        self::assertSame(350, array_column($stored()['role_xp_bonuses'], 'bonus_cents', 'role_id')[$roleId]);
        self::assertSame(['!'], $stored()['excluded_message_prefixes']);

        $this->post($client, $route, ['role_id' => $roleId, 'action' => 'remove']);
        self::assertResponseRedirects($page.'#bonus-roles');
        self::assertCount(4, $stored()['role_xp_bonuses']);
        self::assertNotContains($roleId, array_column($stored()['role_xp_bonuses'], 'role_id'));
    }

    public function testAdministratorCanCreateServerCatalogRows(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $this->post($client, '/app/serveurs/admin/catalogue/ranks', [
            'discord_id' => 'rank-created',
            'name' => 'Étoile',
            'percentage' => '25',
            'bye_title' => 'Étoile filante',
            'is_staff' => '1',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/ranks');

        $this->post($client, '/app/serveurs/admin/catalogue/roles', [
            'name' => 'Alchimiste',
            'percentage' => '40',
            'emoji_source' => 'server',
            'emoji_value' => '<:alchimiste:987654321098765432>',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/roles');

        $this->post($client, '/app/serveurs/admin/catalogue/stats', [
            'name' => 'Sagesse',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/stats');

        $this->post($client, '/app/serveurs/admin/catalogue/elements', [
            'name' => 'Lune',
            'emoji_source' => 'unicode',
            'emoji_value' => '🌙',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/elements');

        $serverId = $this->serverDatabaseId('admin');

        self::assertSame([
            'discord_id' => 'rank-created',
            'name' => 'Étoile',
            'percentage' => 25,
            'bye_title' => 'Étoile filante',
            'is_staff' => 1,
        ], $this->connection()->fetchAssociative(
            'SELECT discord_id, name, percentage, bye_title, is_staff FROM ranks WHERE server_id = ?',
            [$serverId],
        ));
        self::assertSame([
            'name' => 'Alchimiste',
            'percentage' => 40,
            'emoji_source' => 'server',
            'emoji_id' => '987654321098765432',
            'emoji_name' => 'alchimiste',
            'emoji_animated' => 0,
            'emoji_unicode' => null,
        ], $this->connection()->fetchAssociative(
            'SELECT name, percentage, emoji_source, emoji_id, emoji_name, emoji_animated, emoji_unicode FROM roles WHERE server_id = ?',
            [$serverId],
        ));
        self::assertSame('Sagesse', $this->connection()->fetchOne('SELECT name FROM stats WHERE server_id = ?', [$serverId]));
        self::assertSame(
            ['name' => 'Lune', 'emoji_source' => 'unicode', 'emoji_unicode' => '🌙'],
            $this->connection()->fetchAssociative('SELECT name, emoji_source, emoji_unicode FROM elements WHERE server_id = ?', [$serverId]),
        );
    }

    public function testAdministratorCanUpdateAndDeleteServerRoles(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $adminServerId = $this->serverDatabaseId('admin');
        $otherServerId = $this->serverDatabaseId('unrelated');

        $this->connection()->insert('roles', [
            'server_id' => $adminServerId,
            'name' => 'Ancien rôle',
            'percentage' => 12,
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🎭',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $roleId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('roles', [
            'server_id' => $otherServerId,
            'name' => 'Rôle externe',
            'percentage' => 99,
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🌒',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);

        $this->post($client, '/app/serveurs/admin/catalogue/roles/'.$roleId, [
            'name' => 'Nouveau rôle',
            'percentage' => '35',
            'emoji_source' => 'server',
            'emoji_value' => '<:nouveau:555555555555555555>',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/roles');
        self::assertSame([
            'name' => 'Nouveau rôle',
            'percentage' => 35,
            'emoji_source' => 'server',
            'emoji_id' => '555555555555555555',
            'emoji_name' => 'nouveau',
            'emoji_animated' => 0,
            'emoji_unicode' => null,
        ], $this->connection()->fetchAssociative(
            'SELECT name, percentage, emoji_source, emoji_id, emoji_name, emoji_animated, emoji_unicode FROM roles WHERE id = ?',
            [$roleId],
        ));

        $this->post($client, '/app/serveurs/admin/catalogue/roles/'.$roleId.'/supprimer');

        self::assertResponseRedirects('/app/serveurs/admin/configuration/roles');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM roles WHERE server_id = ?', [$adminServerId]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM roles WHERE server_id = ?', [$otherServerId]));
    }

    public function testAdministratorCanUpdateAndDeleteServerCatalogRows(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $adminServerId = $this->serverDatabaseId('admin');
        $otherServerId = $this->serverDatabaseId('unrelated');

        $this->connection()->insert('ranks', [
            'server_id' => $adminServerId,
            'discord_id' => 'rank-old',
            'name' => 'Ancien rang',
            'percentage' => 12,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $rankId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('ranks', [
            'server_id' => $otherServerId,
            'discord_id' => 'rank-other',
            'name' => 'Rang externe',
            'percentage' => 100,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        $this->connection()->insert('stats', [
            'server_id' => $adminServerId,
            'name' => 'Ancienne stat',
        ]);
        $statId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('stats', [
            'server_id' => $otherServerId,
            'name' => 'Stat externe',
        ]);

        $this->connection()->insert('elements', [
            'server_id' => $adminServerId,
            'name' => 'Ancien élément',
            'emoji_source' => 'unicode',
            'emoji_unicode' => '✨',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $elementId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('elements', [
            'server_id' => $otherServerId,
            'name' => 'Élément externe',
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🌒',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);

        $this->post($client, '/app/serveurs/admin/catalogue/ranks/'.$rankId, [
            'discord_id' => 'rank-new',
            'name' => 'Nouveau rang',
            'percentage' => '42',
            'bye_title' => 'Départ solaire',
            'is_staff' => '1',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/ranks');
        self::assertSame([
            'discord_id' => 'rank-new',
            'name' => 'Nouveau rang',
            'percentage' => 42,
            'bye_title' => 'Départ solaire',
            'is_staff' => 1,
        ], $this->connection()->fetchAssociative(
            'SELECT discord_id, name, percentage, bye_title, is_staff FROM ranks WHERE id = ?',
            [$rankId],
        ));

        $this->post($client, '/app/serveurs/admin/catalogue/stats/'.$statId, [
            'name' => 'Nouvelle stat',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/stats');
        self::assertSame('Nouvelle stat', $this->connection()->fetchOne('SELECT name FROM stats WHERE id = ?', [$statId]));

        $this->post($client, '/app/serveurs/admin/catalogue/elements/'.$elementId, [
            'name' => 'Nouvel élément',
            'emoji_source' => 'bot',
            'emoji_value' => '<a:cristal:555555555555555555>',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/elements');
        self::assertSame([
            'name' => 'Nouvel élément',
            'emoji_source' => 'bot',
            'emoji_id' => '555555555555555555',
            'emoji_name' => 'cristal',
            'emoji_animated' => 1,
            'emoji_unicode' => null,
        ], $this->connection()->fetchAssociative(
            'SELECT name, emoji_source, emoji_id, emoji_name, emoji_animated, emoji_unicode FROM elements WHERE id = ?',
            [$elementId],
        ));

        $this->post($client, '/app/serveurs/admin/catalogue/ranks/'.$rankId.'/supprimer');
        self::assertResponseRedirects('/app/serveurs/admin/configuration/ranks');

        $this->post($client, '/app/serveurs/admin/catalogue/stats/'.$statId.'/supprimer');
        self::assertResponseRedirects('/app/serveurs/admin/configuration/stats');

        $this->post($client, '/app/serveurs/admin/catalogue/elements/'.$elementId.'/supprimer');
        self::assertResponseRedirects('/app/serveurs/admin/configuration/elements');

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM ranks WHERE server_id = ?', [$adminServerId]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM stats WHERE server_id = ?', [$adminServerId]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM elements WHERE server_id = ?', [$adminServerId]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM ranks WHERE server_id = ?', [$otherServerId]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM stats WHERE server_id = ?', [$otherServerId]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM elements WHERE server_id = ?', [$otherServerId]));
    }

    public function testAdministratorCanManageRoleStatsAndMessages(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $adminServerId = $this->serverDatabaseId('admin');

        $this->connection()->insert('ranks', [
            'server_id' => $adminServerId,
            'discord_id' => 'rank-admin',
            'name' => 'Novice',
            'percentage' => 30,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $rankId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('roles', [
            'server_id' => $adminServerId,
            'name' => 'Guerrier',
            'percentage' => 100,
            'emoji_source' => 'unicode',
            'emoji_unicode' => '⚔️',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $roleId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('stats', [
            'server_id' => $adminServerId,
            'name' => 'Force',
        ]);
        $statId = (int) $this->connection()->lastInsertId();

        $this->post($client, '/app/serveurs/admin/catalogue/roles/'.$roleId.'/stats', [
            'stat_id' => (string) $statId,
            'percentage' => '80',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/role-stats');
        self::assertSame(80, (int) $this->connection()->fetchOne(
            'SELECT percentage FROM role_stats WHERE role_id = ? AND stat_id = ?',
            [$roleId, $statId],
        ));

        $this->post($client, '/app/serveurs/admin/catalogue/roles/'.$roleId.'/stats', [
            'stat_id' => (string) $statId,
            'percentage' => '25',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/role-stats');
        self::assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM role_stats WHERE role_id = ? AND stat_id = ?',
            [$roleId, $statId],
        ));
        self::assertSame(25, (int) $this->connection()->fetchOne(
            'SELECT percentage FROM role_stats WHERE role_id = ? AND stat_id = ?',
            [$roleId, $statId],
        ));

        $this->post($client, '/app/serveurs/admin/catalogue/ranks/'.$rankId.'/welcome-messages', [
            'message' => 'Bienvenue dans la guilde.',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/ranks');
        $welcomeMessageId = (int) $this->connection()->fetchOne('SELECT id FROM welcome_messages WHERE rank_id = ?', [$rankId]);
        self::assertSame('Bienvenue dans la guilde.', $this->connection()->fetchOne('SELECT message FROM welcome_messages WHERE id = ?', [$welcomeMessageId]));

        $this->post($client, '/app/serveurs/admin/catalogue/ranks/'.$rankId.'/bye-messages', [
            'message' => 'À la prochaine.',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/ranks');
        $byeMessageId = (int) $this->connection()->fetchOne('SELECT id FROM bye_messages WHERE rank_id = ?', [$rankId]);
        self::assertSame('À la prochaine.', $this->connection()->fetchOne('SELECT message FROM bye_messages WHERE id = ?', [$byeMessageId]));

        $this->post($client, '/app/serveurs/admin/catalogue/roles/'.$roleId.'/stats/'.$statId.'/supprimer');
        self::assertResponseRedirects('/app/serveurs/admin/configuration/role-stats');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM role_stats WHERE role_id = ?', [$roleId]));

        $this->post($client, '/app/serveurs/admin/catalogue/ranks/'.$rankId.'/welcome-messages/'.$welcomeMessageId.'/supprimer');
        self::assertResponseRedirects('/app/serveurs/admin/configuration/ranks');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM welcome_messages WHERE rank_id = ?', [$rankId]));

        $this->post($client, '/app/serveurs/admin/catalogue/ranks/'.$rankId.'/bye-messages/'.$byeMessageId.'/supprimer');
        self::assertResponseRedirects('/app/serveurs/admin/configuration/ranks');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM bye_messages WHERE rank_id = ?', [$rankId]));
    }

    public function testAdministratorCanManageMessagesFromDedicatedPages(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $adminServerId = $this->serverDatabaseId('admin');

        $this->connection()->insert('ranks', [
            'server_id' => $adminServerId,
            'discord_id' => 'rank-admin',
            'name' => 'Novice',
            'percentage' => 30,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $rankId = (int) $this->connection()->lastInsertId();

        $this->post($client, '/app/serveurs/admin/catalogue/welcome-messages', [
            'rank_id' => (string) $rankId,
            'message' => 'Bienvenue initial.',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/welcome-messages');
        $welcomeMessageId = (int) $this->connection()->fetchOne('SELECT id FROM welcome_messages WHERE rank_id = ?', [$rankId]);
        self::assertSame('Bienvenue initial.', $this->connection()->fetchOne('SELECT message FROM welcome_messages WHERE id = ?', [$welcomeMessageId]));

        $this->post($client, '/app/serveurs/admin/catalogue/welcome-messages/'.$welcomeMessageId, [
            'message' => 'Bienvenue édité.',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/welcome-messages');
        self::assertSame('Bienvenue édité.', $this->connection()->fetchOne('SELECT message FROM welcome_messages WHERE id = ?', [$welcomeMessageId]));

        $this->post($client, '/app/serveurs/admin/catalogue/bye-messages', [
            'rank_id' => (string) $rankId,
            'message' => 'Départ initial.',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/bye-messages');
        $byeMessageId = (int) $this->connection()->fetchOne('SELECT id FROM bye_messages WHERE rank_id = ?', [$rankId]);
        self::assertSame('Départ initial.', $this->connection()->fetchOne('SELECT message FROM bye_messages WHERE id = ?', [$byeMessageId]));

        $this->post($client, '/app/serveurs/admin/catalogue/bye-messages/'.$byeMessageId, [
            'message' => 'Départ édité.',
        ]);

        self::assertResponseRedirects('/app/serveurs/admin/configuration/bye-messages');
        self::assertSame('Départ édité.', $this->connection()->fetchOne('SELECT message FROM bye_messages WHERE id = ?', [$byeMessageId]));

        $this->post($client, '/app/serveurs/admin/catalogue/welcome-messages/'.$welcomeMessageId.'/supprimer');
        self::assertResponseRedirects('/app/serveurs/admin/configuration/welcome-messages');

        $this->post($client, '/app/serveurs/admin/catalogue/bye-messages/'.$byeMessageId.'/supprimer');
        self::assertResponseRedirects('/app/serveurs/admin/configuration/bye-messages');

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM welcome_messages WHERE rank_id = ?', [$rankId]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM bye_messages WHERE rank_id = ?', [$rankId]));
    }

    public function testMemberCannotCreateServerCatalogRows(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $this->post($client, '/app/serveurs/member/catalogue/stats', [
            'name' => 'Interdit',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM stats'));

        $this->post($client, '/app/serveurs/member/catalogue/welcome-messages', [
            'rank_id' => '1',
            'message' => 'Interdit',
        ]);

        self::assertResponseStatusCodeSame(403);

        $this->post($client, '/app/serveurs/member/catalogue/bye-messages', [
            'rank_id' => '1',
            'message' => 'Interdit',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM welcome_messages'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM bye_messages'));
    }

    public function testCharacterSheetPageIsAvailableToEveryDatabaseAccessibleGuildMember(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $client->request('GET', '/app/serveurs/admin/fiche-personnage');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Fiche personnage');
        self::assertSelectorTextContains('body', 'Serveur Admin');
        self::assertSelectorExists('[data-testid="character-sheet-empty-state"]');
        self::assertSelectorTextContains(
            '[data-testid="character-sheet-empty-state"]',
            'Ton personnage n’a pas encore été créé sur ce serveur.',
        );
        self::assertSelectorTextContains('[data-testid="character-sheet-empty-state"]', '/ficheperso');
        self::assertSelectorNotExists('[data-testid="character-sheet-card"]');

        $client->request('GET', '/app/serveurs/member/fiche-personnage');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Fiche personnage');
        self::assertSelectorTextContains('body', 'Serveur Membre');
    }

    public function testCharacterSheetDisplaysOnlyTheConnectedMembersServerCharacter(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);
        $this->connection()->update('discord_users', ['avatar' => 'avatar-hash'], ['discord_id' => '42']);
        $this->seedCharacterSheetFixtures();

        $crawler = $client->request('GET', '/app/serveurs/admin/fiche-personnage');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="character-sheet-card"]');
        self::assertSelectorTextContains('[data-testid="character-sheet-identity"]', 'Melaine');
        self::assertSelectorExists(
            '[data-testid="character-sheet-identity"] img[alt="Avatar de Melaine"][src="https://cdn.discordapp.com/avatars/42/avatar-hash.webp?size=128"]',
        );
        self::assertSelectorTextContains('[data-testid="character-sheet-rank"]', 'Floraison');
        self::assertSelectorTextContains('[data-testid="character-sheet-role"]', 'Alchimiste');
        self::assertSelectorTextContains('[data-testid="character-sheet-role"]', '🧪');
        self::assertSelectorTextContains('[data-testid="character-sheet-elements"]', 'Ambre');
        self::assertSelectorTextContains('[data-testid="character-sheet-elements"]', 'Lune');
        self::assertSelectorTextContains('[data-testid="character-sheet-elements"]', '🌙');
        self::assertSelectorTextContains('[data-testid="character-sheet-stats"]', 'Agilité');
        self::assertSelectorTextContains('[data-testid="character-sheet-stats"]', '7');
        self::assertSelectorTextContains('[data-testid="character-sheet-stats"]', 'Éther');
        self::assertSelectorTextContains('[data-testid="character-sheet-stats"]', '12');
        self::assertSelectorExists(
            '[data-testid="character-sheet-elements"] img[src="https://cdn.discordapp.com/emojis/123456789012345678.webp?size=64&quality=lossless"]',
        );
        self::assertStringContainsString(
            'bo-sheet-stats',
            $crawler->filter('[data-testid="character-sheet-stats"]')->attr('class') ?? '',
        );
        self::assertSelectorTextNotContains('[data-testid="character-sheet"]', 'Personnage voisin');
        self::assertSelectorTextNotContains('[data-testid="character-sheet"]', 'Personnage autre serveur');
        self::assertSelectorNotExists('[data-testid="character-sheet-empty-state"]');
    }

    public function testProgressionRecordsPageShowsTheServerBoardToItsMembers(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $client->request('GET', '/app/serveurs/member/hauts-faits');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Hauts-faits');
        self::assertSelectorExists('[data-testid="progression-records-empty"]');
        self::assertSelectorExists('[data-testid="server-sidebar"] a[href="/app/serveurs/member/fiche-personnage"]');
        self::assertSelectorExists('[data-testid="server-sidebar"] a[href="/app/serveurs/member/hauts-faits"][aria-current="page"]');
        self::assertSelectorNotExists('[data-testid="server-sidebar"] a[href="/app/serveurs/member/configuration"]');

        $serverId = (int) $this->connection()->fetchOne("SELECT id FROM discord_servers WHERE discord_id = 'admin'");
        $otherServerId = (int) $this->connection()->fetchOne("SELECT id FROM discord_servers WHERE discord_id = 'member'");
        $record = static fn (int $server, string $player, ?string $name, string $category, int $value): array => [
            'server_id' => $server,
            'user_discord_id' => $player,
            'player_name' => $name,
            'category' => $category,
            'value' => $value,
            'achieved_at' => '2026-12-08 21:30:00',
        ];
        foreach ([
            $record($serverId, '7', 'Astrée', 'total_xp', 18250),
            $record($serverId, '42', 'Melaine', 'total_xp', 9000),
            $record($serverId, '8', null, 'rank_1_to_2', 93780),
            $record($serverId, '7', 'Astrée', 'first_rank_1_to_2', 1796763600),
            $record($otherServerId, '9', 'Voisine', 'total_xp', 99999),
        ] as $row) {
            $this->connection()->insert('progression_records', $row);
        }

        $crawler = $client->request('GET', '/app/serveurs/admin/hauts-faits');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="progression-records-empty"]');
        $total = $crawler->filter('[data-testid="record-category-total_xp"] li');
        self::assertCount(2, $total);
        self::assertStringContainsString('Astrée', $total->eq(0)->text());
        self::assertStringContainsString('18 250 XP', $total->eq(0)->text());
        self::assertStringContainsString('08/12/2026', $total->eq(0)->text());
        self::assertStringContainsString('is-viewer', $total->eq(1)->attr('class') ?? '');
        self::assertSelectorTextContains('[data-testid="record-category-rank_1_to_2"]', 'Pseudo inconnu');
        self::assertSelectorTextContains('[data-testid="record-category-rank_1_to_2"]', '1 j 2 h');
        self::assertSelectorTextContains('[data-testid="record-first-rank_1_to_2"]', 'Astrée');
        self::assertSelectorTextContains('[data-testid="record-stat-active_members"]', '30 derniers jours');
        self::assertSelectorTextContains('[data-testid="record-channels"]', 'Aucune XP distribuée');
        self::assertSelectorTextContains('[data-testid="record-category-constellation_4_to_5"]', 'Aucun haut-fait');
        self::assertSelectorTextNotContains('[data-testid="progression-records"]', 'Voisine');

        $client->request('GET', '/app/serveurs/unknown/hauts-faits');
        self::assertResponseStatusCodeSame(404);
    }

    public function testProgressionRecordsHidePrivateChannelNamesFromMembers(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);
        foreach (['admin', 'member'] as $guildId) {
            $serverId = $this->connection()->fetchOne('SELECT id FROM discord_servers WHERE discord_id = ?', [$guildId]);
            foreach (['11' => 20, '22' => 10] as $channelId => $xp) {
                $this->connection()->insert('channel_xp', ['server_id' => $serverId, 'channel_id' => (string) $channelId, 'xp' => $xp]);
            }
        }
        $channels = [['id' => '11', 'name' => 'general', 'label' => '#general', 'type' => 0], ['id' => '22', 'name' => 'secret', 'label' => '#secret', 'type' => 0]];
        self::getContainer()->set(DiscordGuildResourcesProviderInterface::class, new FakeDiscordGuildResourcesProvider($channels, []));
        self::getContainer()->set(DiscordGuildResourcesClientInterface::class, new class () implements DiscordGuildResourcesClientInterface {
            public function fetchGuildChannels(string $guildId): array
            {
                return [['id' => '11'], ['id' => '22', 'permission_overwrites' => [['id' => $guildId, 'deny' => '1024', 'allow' => '0']]]];
            }

            public function fetchGuildRoles(string $guildId): array
            {
                return [['id' => $guildId, 'permissions' => '1024']];
            }
        });

        $client->request('GET', '/app/serveurs/member/hauts-faits');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="record-channels"]', '#general');
        self::assertSelectorExists('[data-testid="record-channels"] .bo-record-redacted');
        self::assertStringNotContainsString('secret', (string) $client->getResponse()->getContent());

        $client->request('GET', '/app/serveurs/admin/hauts-faits');
        self::assertSelectorTextContains('[data-testid="record-channels"]', '#secret');
    }

    public function testUnknownServerReturnsNotFound(): void
    {
        $client = self::createClient();
        $this->resetDatabase();
        $this->seedPersistentBackofficeAccess($client);

        $client->request('GET', '/app/serveurs/unknown/fiche-personnage');

        self::assertResponseStatusCodeSame(404);
    }

    private function seedKnownDiscordServer(string $discordId, string $name, ?string $icon): int
    {
        $this->connection()->insert('discord_servers', [
            'discord_id' => $discordId,
            'name' => $name,
            'icon' => $icon,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        return (int) $this->connection()->lastInsertId();
    }

    private function seedPersistentBackofficeAccess(KernelBrowser $client): void
    {
        $adminServerId = $this->seedKnownDiscordServer('admin', 'Serveur Admin', 'static-icon-hash');
        $memberServerId = $this->seedKnownDiscordServer('member', 'Serveur Membre', null);
        $this->seedKnownDiscordServer('unrelated', 'Serveur Non Lié', null);

        $this->connection()->insert('discord_users', [
            'discord_id' => '42',
            'username' => 'melaine',
            'global_name' => 'Melaine',
            'avatar' => null,
            'global_roles' => '[]',
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $userId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('discord_server_members', [
            'user_id' => $userId,
            'server_id' => $adminServerId,
            'owner' => 0,
            'permissions' => '8',
            'can_manage_configuration' => 1,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);
        $this->connection()->insert('discord_server_members', [
            'user_id' => $userId,
            'server_id' => $memberServerId,
            'owner' => 0,
            'permissions' => '0',
            'can_manage_configuration' => 0,
            'created_at' => '2026-07-06 10:00:00',
            'updated_at' => '2026-07-06 10:00:00',
        ]);

        $session = self::getContainer()->get('session.factory')->createSession();
        $session->set('gachamelia.discord_user_id', $userId);
        $session->save();

        $client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
    }

    private function seedCharacterSheetFixtures(): void
    {
        $adminServerId = $this->serverDatabaseId('admin');
        $memberServerId = $this->serverDatabaseId('member');

        $this->connection()->insert('ranks', [
            'server_id' => $adminServerId,
            'discord_id' => 'rank-floraison',
            'name' => 'Floraison',
            'percentage' => 100,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-26 10:00:00',
            'updated_at' => '2026-07-26 10:00:00',
        ]);
        $rankId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('roles', [
            'server_id' => $adminServerId,
            'name' => 'Alchimiste',
            'percentage' => 100,
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🧪',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $roleId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('elements', [
            'server_id' => $adminServerId,
            'name' => 'Lune',
            'emoji_source' => 'unicode',
            'emoji_unicode' => '🌙',
            'emoji_id' => null,
            'emoji_name' => null,
            'emoji_animated' => 0,
        ]);
        $moonId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('elements', [
            'server_id' => $adminServerId,
            'name' => 'Ambre',
            'emoji_source' => 'server',
            'emoji_unicode' => null,
            'emoji_id' => '123456789012345678',
            'emoji_name' => 'ambre',
            'emoji_animated' => 0,
        ]);
        $amberId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('stats', [
            'server_id' => $adminServerId,
            'name' => 'Éther',
        ]);
        $etherId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('stats', [
            'server_id' => $adminServerId,
            'name' => 'Agilité',
        ]);
        $agilityId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('users', [
            'server_id' => $adminServerId,
            'discord_id' => '42',
            'rank_id' => $rankId,
            'role_id' => $roleId,
            'created_at' => '2026-07-26 10:00:00',
            'updated_at' => '2026-07-26 10:00:00',
        ]);
        $userId = (int) $this->connection()->lastInsertId();

        $this->connection()->insert('users_elements', [
            'server_id' => $adminServerId,
            'user_id' => $userId,
            'element_id' => $moonId,
        ]);
        $this->connection()->insert('users_elements', [
            'server_id' => $adminServerId,
            'user_id' => $userId,
            'element_id' => $amberId,
        ]);
        $this->connection()->insert('user_stats', [
            'server_id' => $adminServerId,
            'user_id' => $userId,
            'stat_id' => $etherId,
            'value' => 12,
        ]);
        $this->connection()->insert('user_stats', [
            'server_id' => $adminServerId,
            'user_id' => $userId,
            'stat_id' => $agilityId,
            'value' => 7,
        ]);

        $this->connection()->insert('ranks', [
            'server_id' => $adminServerId,
            'discord_id' => 'rank-neighbor',
            'name' => 'Personnage voisin',
            'percentage' => 0,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-26 10:00:00',
            'updated_at' => '2026-07-26 10:00:00',
        ]);
        $neighborRankId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('users', [
            'server_id' => $adminServerId,
            'discord_id' => '99',
            'rank_id' => $neighborRankId,
            'role_id' => null,
            'created_at' => '2026-07-26 10:00:00',
            'updated_at' => '2026-07-26 10:00:00',
        ]);

        $this->connection()->insert('ranks', [
            'server_id' => $memberServerId,
            'discord_id' => 'rank-other-server',
            'name' => 'Personnage autre serveur',
            'percentage' => 100,
            'bye_title' => null,
            'is_staff' => 0,
            'created_at' => '2026-07-26 10:00:00',
            'updated_at' => '2026-07-26 10:00:00',
        ]);
        $otherServerRankId = (int) $this->connection()->lastInsertId();
        $this->connection()->insert('users', [
            'server_id' => $memberServerId,
            'discord_id' => '42',
            'rank_id' => $otherServerRankId,
            'role_id' => null,
            'created_at' => '2026-07-26 10:00:00',
            'updated_at' => '2026-07-26 10:00:00',
        ]);
    }

    private function serverDatabaseId(string $discordId): int
    {
        $serverId = $this->connection()->fetchOne('SELECT id FROM discord_servers WHERE discord_id = ?', [$discordId]);

        self::assertIsNumeric($serverId);

        return (int) $serverId;
    }
}

final class FakeDiscordApiClient implements DiscordApiClientInterface
{
    public ?string $redirectUri = null;

    public function exchangeCodeForAccessToken(string $code, string $redirectUri): string
    {
        $this->redirectUri = $redirectUri;

        return 'fake-access-token';
    }

    public function fetchCurrentUser(string $accessToken): array
    {
        return [
            'id' => '42',
            'username' => 'melaine',
            'global_name' => 'Melaine',
            'avatar' => 'avatar-hash',
        ];
    }

    public function fetchCurrentUserGuilds(string $accessToken): array
    {
        return [
            ['id' => 'admin', 'name' => 'Serveur Admin', 'icon' => 'fresh-icon', 'owner' => false, 'permissions' => '8'],
            ['id' => 'member', 'name' => 'Serveur Membre', 'icon' => null, 'owner' => false, 'permissions' => '0'],
            ['id' => 'without-bot', 'name' => 'Serveur Sans Bot', 'icon' => null, 'owner' => true, 'permissions' => '8'],
        ];
    }
}

final readonly class FakeDiscordGuildResourcesProvider implements DiscordGuildResourcesProviderInterface
{
    /**
     * @param list<array{id: string, name: string, label: string, type: int}>                    $channels
     * @param list<array{id: string, name: string, label: string, position: int, managed: bool}> $roles
     */
    public function __construct(
        private array $channels,
        private array $roles,
    ) {
    }

    public function resourcesForGuild(string $guildId, bool $fresh = false): array
    {
        return [
            'channels' => $this->channels,
            'roles' => $this->roles,
        ];
    }
}
