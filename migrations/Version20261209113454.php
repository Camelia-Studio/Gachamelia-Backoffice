<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209113454 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Keep the top 5 progression records (achievements) of each server.';
    }

    #[\Override]
    public function isTransactional(): bool
    {
        return false;
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE progression_records (id BIGINT AUTO_INCREMENT NOT NULL, user_discord_id VARCHAR(32) NOT NULL, player_name VARCHAR(100) DEFAULT NULL, category VARCHAR(32) NOT NULL, value BIGINT NOT NULL, achieved_at DATETIME NOT NULL, server_id BIGINT NOT NULL, user_id BIGINT DEFAULT NULL, UNIQUE INDEX uniq_progression_records_player (server_id, category, user_discord_id), INDEX IDX_FFC884A81844E6B7 (server_id), INDEX IDX_FFC884A8A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE progression_records ADD CONSTRAINT FK_FFC884A81844E6B7 FOREIGN KEY (server_id) REFERENCES discord_servers (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE progression_records ADD CONSTRAINT FK_FFC884A8A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE progression_records DROP FOREIGN KEY FK_FFC884A81844E6B7');
        $this->addSql('ALTER TABLE progression_records DROP FOREIGN KEY FK_FFC884A8A76ED395');
        $this->addSql('DROP TABLE progression_records');
    }
}
