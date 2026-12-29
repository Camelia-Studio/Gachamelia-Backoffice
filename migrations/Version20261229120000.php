<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Track XP per channel and drop the per player daily average records.';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        return false;
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE channel_xp (id BIGINT AUTO_INCREMENT NOT NULL, channel_id VARCHAR(32) NOT NULL, xp BIGINT NOT NULL, server_id BIGINT NOT NULL, INDEX IDX_3BF656C71844E6B7 (server_id), UNIQUE INDEX uniq_channel_xp_server_channel (server_id, channel_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE channel_xp ADD CONSTRAINT FK_3BF656C71844E6B7 FOREIGN KEY (server_id) REFERENCES discord_servers (id) ON DELETE CASCADE');
        // La catégorie n'existe plus : ses lignes ne pourraient plus être lues.
        $this->addSql("DELETE FROM progression_records WHERE category = 'daily_average_xp'");
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE channel_xp');
    }
}
