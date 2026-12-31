<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231102000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Separate individual recipe ratings from historical written opinions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recipe ADD comments_enabled BOOLEAN DEFAULT TRUE NOT NULL');
        $this->addSql('ALTER TABLE recipe_review ALTER rating DROP NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE recipe_rating (
                user_id UUID NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
                recipe_id UUID NOT NULL REFERENCES recipe(id) ON DELETE CASCADE,
                rating SMALLINT NOT NULL CHECK (rating BETWEEN 1 AND 5),
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (user_id, recipe_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_recipe_rating_recipe ON recipe_rating (recipe_id)');
        $this->addSql(<<<'SQL'
            INSERT INTO recipe_rating (user_id, recipe_id, rating, created_at, updated_at)
            SELECT DISTINCT ON (rv.user_id, rv.recipe_id) rv.user_id, rv.recipe_id, rv.rating, rv.created_at, rv.created_at
            FROM recipe_review rv
            WHERE rv.status IN ('published', 'approved')
              AND NOT EXISTS (SELECT 1 FROM content_moderation cm WHERE cm.target_type = 'review' AND cm.target_id = rv.id AND cm.visibility = 'hidden')
            ORDER BY rv.user_id, rv.recipe_id, rv.created_at DESC, rv.id DESC
            SQL);
        $this->addSql('CREATE TRIGGER invalidate_discovery AFTER INSERT OR UPDATE OR DELETE OR TRUNCATE ON recipe_rating FOR EACH STATEMENT EXECUTE FUNCTION invalidate_discovery_cache()');
        $this->addSql('UPDATE discovery_cache_revision SET revision = gen_random_uuid()');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Independent ratings cannot be merged back into historical comments without losing votes. Restore a verified backup instead.');
    }
}
