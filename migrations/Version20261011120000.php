<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261011120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add soft deletion timestamp to recipes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recipe ADD deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_recipe_deleted_at ON recipe (deleted_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_recipe_deleted_at');
        $this->addSql('ALTER TABLE recipe DROP deleted_at');
    }
}
