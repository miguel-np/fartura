<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260928170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add localized recipe content, localized slug history and public author names.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE app_user ADD public_display_name VARCHAR(80) DEFAULT NULL");

        $this->addSql(<<<'SQL'
            CREATE TABLE recipe_localization (
                id UUID NOT NULL,
                recipe_id UUID NOT NULL,
                version_id UUID NOT NULL,
                locale VARCHAR(2) NOT NULL,
                slug VARCHAR(180) NOT NULL,
                title VARCHAR(180) NOT NULL,
                description TEXT DEFAULT NULL,
                ingredient_text JSON NOT NULL,
                step_text JSON NOT NULL,
                is_published BOOLEAN NOT NULL DEFAULT FALSE,
                published_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                modified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY(id),
                CONSTRAINT uniq_recipe_localization_version_locale UNIQUE (version_id, locale),
                CONSTRAINT chk_recipe_localization_locale CHECK (locale IN ('es', 'gl')),
                CONSTRAINT fk_recipe_localization_recipe FOREIGN KEY (recipe_id)
                    REFERENCES recipe (id) ON DELETE CASCADE,
                CONSTRAINT fk_recipe_localization_version FOREIGN KEY (version_id)
                    REFERENCES recipe_version (id) ON DELETE CASCADE
            )
        SQL);
        $this->addSql('CREATE INDEX idx_recipe_localization_public ON recipe_localization (locale, is_published, version_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE recipe_localized_slug (
                id UUID NOT NULL,
                recipe_id UUID NOT NULL,
                locale VARCHAR(2) NOT NULL,
                slug VARCHAR(180) NOT NULL,
                is_current BOOLEAN NOT NULL,
                is_public BOOLEAN NOT NULL DEFAULT FALSE,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id),
                CONSTRAINT uniq_recipe_localized_slug_locale_slug UNIQUE (locale, slug),
                CONSTRAINT chk_recipe_localized_slug_locale CHECK (locale IN ('es', 'gl')),
                CONSTRAINT fk_recipe_localized_slug_recipe FOREIGN KEY (recipe_id)
                    REFERENCES recipe (id) ON DELETE CASCADE
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_recipe_localized_slug_current ON recipe_localized_slug (recipe_id, locale) WHERE is_current = TRUE');
        $this->addSql('CREATE INDEX idx_recipe_localized_slug_recipe ON recipe_localized_slug (recipe_id, locale)');

        $this->addSql(<<<'SQL'
            INSERT INTO recipe_localization (
                id, recipe_id, version_id, locale, slug, title, description,
                ingredient_text, step_text, is_published
            )
            SELECT
                gen_random_uuid(),
                r.id,
                v.id,
                'es',
                r.slug,
                v.title,
                v.description,
                COALESCE((
                    SELECT json_agg(json_build_object(
                        'position', i.position,
                        'reference', i.ingredient_reference,
                        'preparation', i.preparation
                    ) ORDER BY i.position)
                    FROM recipe_ingredient i
                    WHERE i.version_id = v.id
                ), '[]'::json),
                COALESCE((
                    SELECT json_agg(json_build_object(
                        'position', s.position,
                        'instruction', s.instruction
                    ) ORDER BY s.position)
                    FROM recipe_step s
                    WHERE s.version_id = v.id
                ), '[]'::json),
                v.status = 'published'
            FROM recipe_version v
            INNER JOIN recipe r ON r.id = v.recipe_id
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO recipe_localized_slug (id, recipe_id, locale, slug, is_current, is_public, created_at)
            SELECT gen_random_uuid(), r.id, 'es', r.slug,
                   EXISTS (SELECT 1 FROM recipe_version v WHERE v.recipe_id = r.id AND v.status = 'published'),
                   EXISTS (SELECT 1 FROM recipe_version v WHERE v.recipe_id = r.id AND v.status = 'published'),
                   CURRENT_TIMESTAMP
            FROM recipe r
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE recipe_localized_slug');
        $this->addSql('DROP TABLE recipe_localization');
        $this->addSql('ALTER TABLE app_user DROP public_display_name');
    }
}
