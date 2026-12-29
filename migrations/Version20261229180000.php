<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229180000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Choose which member role makes a channel public in the progression records.';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        return false;
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE discord_servers ADD public_channel_role_id VARCHAR(32) DEFAULT NULL');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE discord_servers DROP public_channel_role_id');
    }
}
