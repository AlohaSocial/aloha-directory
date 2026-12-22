<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Changes of a listed server\'s name, description or images wait in the queue until a curator has seen them.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE server ADD identity_changed_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE server DROP identity_changed_at');
    }
}
