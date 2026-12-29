<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class GuideControllerTest extends WebTestCase
{
    private const string BOT_WIKI = 'https://git.crystalyx.net/camelia-studio/Gachamelia/wiki';
    private const string SITE_WIKI = 'https://git.crystalyx.net/camelia-studio/Gachamelia-Backoffice/wiki';

    public function testGuideHomeLinksToBothGuides(): void
    {
        $client = self::createClient();
        $client->request('GET', '/guide');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Guide de Gachamélia');
        self::assertSelectorExists('a[data-testid="guide-admin-link"][href="/guide/administrateur"]');
        self::assertSelectorExists('a[data-testid="guide-members-link"][href="/guide/membres"]');
        self::assertSelectorExists(\sprintf('a[href="%s"]', self::BOT_WIKI));
        self::assertSelectorExists(\sprintf('a[href="%s"]', self::SITE_WIKI));
        self::assertSelectorExists('.gd-bar [data-theme-toggle]');
        self::assertSelectorExists('.gd-bar-links a[href="/guide"][aria-current="page"]');
        self::assertSelectorExists('meta[name="robots"][content="index, follow"]');
    }

    public function testAdminGuideCoversConfigurationSteps(): void
    {
        $client = self::createClient();
        $client->request('GET', '/guide/administrateur');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', "Guide de l'administrateur");
        foreach (['ajouter', 'connexion', 'reglages', 'catalogue', 'messages', 'progression', 'modeles'] as $section) {
            self::assertSelectorExists(\sprintf('.gd-toc a[href="#%1$s"]', $section));
            self::assertSelectorExists('#'.$section);
        }
        self::assertSelectorTextContains('#ajouter', 'Gérer le serveur');
        self::assertSelectorTextContains('#ajouter', 'Joindre des fichiers');
        self::assertSelectorExists('#ajouter a[href="https://discord.com/oauth2/authorize?client_id=1307781311124996137"]');
        self::assertSelectorTextContains('#connexion', 'Gérer le serveur');
        self::assertSelectorTextContains('#messages', '%username%');
        self::assertSelectorTextContains('#progression .gd-table', 'XP par message normal');
        self::assertSelectorExists('a[href="/app"]');
        self::assertSelectorExists('a[href="/guide/membres"]');
        self::assertSelectorExists('link[rel="canonical"][href="http://localhost/guide/administrateur"]');
    }

    public function testMembersGuideDocumentsTheCommands(): void
    {
        $client = self::createClient();
        $client->request('GET', '/guide/membres');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Guide des membres');
        self::assertSelectorTextContains('#fiche', '/ficheperso');
        self::assertSelectorTextContains('#fiche', 'utilisateur');
        self::assertSelectorTextContains('#rarete', 'Constellations');
        self::assertSelectorExists(\sprintf('a[href="%s/Glossaire"]', self::BOT_WIKI));
        self::assertSelectorExists('a[href="/guide/administrateur"]');
    }

    public function testLandingLinksToTheGuides(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertSelectorExists('a[data-testid="landing-guide-link"][href="/guide"]');
        self::assertSelectorExists('.lp-drawer a[href="/guide"]');
        self::assertSelectorExists('.lp-panel a[href="/guide/membres"]');
        self::assertSelectorExists('.lp-panel--ink a[href="/guide/administrateur"]');
    }

    public function testSitemapListsTheGuidePages(): void
    {
        $client = self::createClient();
        $client->request('GET', '/sitemap.xml');

        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('<loc>http://localhost/guide</loc>', $content);
        self::assertStringContainsString('<loc>http://localhost/guide/administrateur</loc>', $content);
        self::assertStringContainsString('<loc>http://localhost/guide/membres</loc>', $content);
    }
}
