<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261008090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add optional recipe cover media reference';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE recipe ADD cover_media_id UUID DEFAULT NULL");
        $this->addSql("CREATE INDEX idx_recipe_cover_media ON recipe (cover_media_id)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DROP INDEX idx_recipe_cover_media");
        $this->addSql("ALTER TABLE recipe DROP cover_media_id");
    }
}
