<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229151000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index literal substring searches on published recipe titles and descriptions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $this->addSql('CREATE STATISTICS recipe_search_title_stats ON (lower(title)) FROM recipe_localization');
        $this->addSql('CREATE STATISTICS recipe_search_description_stats ON (lower(description)) FROM recipe_localization');
        $this->addSql('CREATE INDEX idx_recipe_public_title_trgm ON recipe_localization USING gin (lower(title) gin_trgm_ops) WHERE is_published');
        $this->addSql('CREATE INDEX idx_recipe_public_description_trgm ON recipe_localization USING gin (lower(description) gin_trgm_ops) WHERE is_published');
        $this->addSql('ANALYZE recipe_localization');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_recipe_public_description_trgm');
        $this->addSql('DROP INDEX idx_recipe_public_title_trgm');
        $this->addSql('DROP STATISTICS recipe_search_description_stats');
        $this->addSql('DROP STATISTICS recipe_search_title_stats');
    }
}
