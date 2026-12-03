<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203221500 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Track the duration of awarded voice XP periods independently of XP bonuses.';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        return false;
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_daily_xp ADD voice_minutes SMALLINT DEFAULT 0 NOT NULL');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_daily_xp DROP voice_minutes');
    }
}
