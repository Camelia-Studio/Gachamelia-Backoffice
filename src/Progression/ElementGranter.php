<?php

declare(strict_types=1);

namespace App\Progression;

use App\Entity\Element;
use App\Entity\GachaUser;
use Doctrine\ORM\EntityManagerInterface;
use Random\Randomizer;

/**
 * Accorde les éléments supplémentaires d'une fiche (#29) : un deuxième à l'obtention de la rareté 5★
 * et un troisième à l'obtention de la troisième constellation.
 */
final readonly class ElementGranter
{
    public const int SECOND_ELEMENT_TIER = 5;

    public const int THIRD_ELEMENT_CONSTELLATION = 3;

    private Randomizer $randomizer;

    public function __construct(
        private EntityManagerInterface $entityManager,
        ?Randomizer $randomizer = null,
    ) {
        $this->randomizer = $randomizer ?? new Randomizer();
    }

    /**
     * Applique les paliers franchis lors d'un gain d'XP.
     *
     * @param list<int> $rankUps           raretés obtenues pendant le gain
     * @param int       $newConstellations constellations obtenues pendant le gain
     *
     * @return list<Element> éléments accordés
     */
    public function grantForProgression(GachaUser $user, array $rankUps, int $newConstellations): array
    {
        $milestones = 0;
        if (\in_array(self::SECOND_ELEMENT_TIER, $rankUps, true)) {
            ++$milestones;
        }
        $constellations = $user->constellations();
        if ($constellations >= self::THIRD_ELEMENT_CONSTELLATION
            && $constellations - $newConstellations < self::THIRD_ELEMENT_CONSTELLATION) {
            ++$milestones;
        }

        $granted = [];
        for ($i = 0; $i < $milestones; ++$i) {
            $element = $this->pickMissingElement($user);
            if (!$element instanceof Element) {
                break;
            }
            $user->addElement($element);
            $granted[] = $element;
        }

        return $granted;
    }

    private function pickMissingElement(GachaUser $user): ?Element
    {
        $owned = [];
        foreach ($user->elements() as $element) {
            $owned[spl_object_id($element)] = true;
        }

        $candidates = [];
        foreach ($this->entityManager->getRepository(Element::class)->findBy(['server' => $user->server()], ['name' => 'ASC']) as $element) {
            if ($element instanceof Element && !isset($owned[spl_object_id($element)])) {
                $candidates[] = $element;
            }
        }

        if ([] === $candidates) {
            return null;
        }

        return $candidates[$this->randomizer->getInt(0, \count($candidates) - 1)];
    }
}
