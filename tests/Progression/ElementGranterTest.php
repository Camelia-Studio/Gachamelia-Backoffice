<?php

declare(strict_types=1);

namespace App\Tests\Progression;

use App\Entity\DiscordServer;
use App\Entity\Element;
use App\Entity\GachaUser;
use App\Progression\ElementGranter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class ElementGranterTest extends TestCase
{
    private DiscordServer $server;

    /** @var list<Element> */
    private array $elements = [];

    protected function setUp(): void
    {
        $this->server = new DiscordServer('guild-1', 'Guild');
        foreach (['Ambre', 'Brume', 'Sève'] as $name) {
            $this->elements[] = new Element($this->server, $name);
        }
    }

    /**
     * @param list<int> $rankUps
     */
    #[DataProvider('provideGrantsOneElementPerMilestoneReachedCases')]
    public function testGrantsOneElementPerMilestoneReached(array $rankUps, int $constellationsAfter, int $newConstellations, int $expectedGranted): void
    {
        $user = $this->user($constellationsAfter);

        $granted = $this->granter()->grantForProgression($user, $rankUps, $newConstellations);

        self::assertCount($expectedGranted, $granted);
        self::assertCount(1 + $expectedGranted, $user->elements());
        self::assertCount(\count($user->elements()), array_unique(array_map(spl_object_id(...), $user->elements()->toArray())));
    }

    /** @return iterable<string, array{list<int>, int, int, int}> */
    public static function provideGrantsOneElementPerMilestoneReachedCases(): iterable
    {
        yield 'gain sans palier' => [[], 0, 0, 0];
        yield 'passage à 4★' => [[4], 0, 0, 0];
        yield 'passage à 5★' => [[5], 0, 0, 1];
        yield 'deuxième constellation' => [[], 2, 1, 0];
        yield 'troisième constellation' => [[], 3, 1, 1];
        yield 'quatrième constellation' => [[], 4, 1, 0];
        yield 'troisième constellation franchie en un gain' => [[], 4, 3, 1];
        yield '5★ et troisième constellation en un gain' => [[4, 5], 3, 3, 2];
    }

    public function testStopsWhenTheCatalogueHasNoMissingElement(): void
    {
        $user = $this->user(3);
        $user->addElement($this->elements[1]);
        $user->addElement($this->elements[2]);

        self::assertSame([], $this->granter()->grantForProgression($user, [5], 3));
        self::assertCount(3, $user->elements());
    }

    private function user(int $constellations): GachaUser
    {
        $user = new GachaUser($this->server, 'user-1');
        $user->addElement($this->elements[0]);
        (new \ReflectionProperty(GachaUser::class, 'constellations'))->setValue($user, $constellations);

        return $user;
    }

    private function granter(): ElementGranter
    {
        $repository = self::createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(fn (): array => $this->elements);
        $manager = self::createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);

        return new ElementGranter($manager, new Randomizer(new Mt19937(29)));
    }
}
