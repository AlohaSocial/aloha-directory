<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Failed logo and banner fetches are tried again: number of attempts and time of the next one.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE server ADD media_attempts INT DEFAULT 0 NOT NULL, ADD media_retry_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE server DROP media_attempts, DROP media_retry_at');
    }
}
