<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218090000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Add the quick leave filter (delayed welcome, no bye for quick leaves) to discord servers.';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        return false;
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE discord_servers ADD quick_leave_filter_enabled TINYINT DEFAULT 0 NOT NULL, ADD quick_leave_delay_minutes SMALLINT DEFAULT 10 NOT NULL');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE discord_servers DROP quick_leave_filter_enabled, DROP quick_leave_delay_minutes');
    }
}
