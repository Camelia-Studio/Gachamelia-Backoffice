<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\GachaUser;
use App\Progression\ProgressionRecordKeeper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reconstitue les hauts-faits depuis les totaux et le journal de progression. Les pseudos
 * restent inconnus jusqu'au prochain gain d'XP de chaque joueur.
 */
#[AsCommand(name: 'app:progression-records:rebuild', description: 'Reconstitue les hauts-faits de progression depuis le journal.')]
final readonly class RebuildProgressionRecordsCommand
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ProgressionRecordKeeper $records,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $count = 0;
        foreach ($this->entityManager->getRepository(GachaUser::class)->findBy([], ['id' => 'ASC']) as $user) {
            $this->entityManager->wrapInTransaction(function () use ($user): void {
                $this->records->record($user, passages: true, history: true);
            });
            ++$count;
        }
        $output->writeln(\sprintf('%d joueur(s) pris en compte.', $count));

        return Command::SUCCESS;
    }
}
