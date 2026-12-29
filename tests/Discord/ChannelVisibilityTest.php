<?php

declare(strict_types=1);

namespace App\Tests\Discord;

use App\Discord\ChannelVisibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[CoversClass(ChannelVisibility::class)]
final class ChannelVisibilityTest extends TestCase
{
    private const string VIEW = '1024';

    public static function setUpBeforeClass(): void
    {
        // Les faux clients sont déclarés à côté du test du fournisseur.
        require_once __DIR__.'/DiscordGuildResourcesProviderTest.php';
    }

    public function testEveryoneAndMemberRoleDecideWhichChannelsArePublic(): void
    {
        $deny = static fn (string $id): array => ['id' => $id, 'deny' => self::VIEW, 'allow' => '0'];
        $allow = static fn (string $id): array => ['id' => $id, 'allow' => self::VIEW, 'deny' => '0'];
        $client = new FakeDiscordGuildResourcesClient([
            ['id' => 'general'],
            ['id' => 'members', 'permission_overwrites' => [$deny('guild'), $allow('member')]],
            ['id' => 'staff', 'permission_overwrites' => [$deny('guild'), $allow('staff-role')]],
            ['id' => 'newcomers', 'permission_overwrites' => [$deny('member')]],
        ], [
            ['id' => 'guild', 'permissions' => self::VIEW],
            ['id' => 'member', 'permissions' => '0'],
        ]);
        $visibility = new ChannelVisibility($client, new ArrayAdapter(), 0);

        self::assertSame(['general', 'newcomers'], $visibility->publicChannelIds('guild', null));
        self::assertSame(['general', 'members', 'newcomers'], $visibility->publicChannelIds('guild', 'member'));
        self::assertSame(['general', 'newcomers'], $visibility->publicChannelIds('guild', 'deleted-role'));
    }

    public function testNothingIsPublicWhenDiscordIsUnavailable(): void
    {
        $visibility = new ChannelVisibility(new FailingDiscordGuildResourcesClient(), new ArrayAdapter(), 60);

        self::assertSame([], $visibility->publicChannelIds('guild', null));
    }
}
