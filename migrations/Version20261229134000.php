<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229134000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enforce ownership of recipe versions, localizations and optional cover media.';
    }

    public function up(Schema $schema): void
    {
        // Fail without rewriting associations or disclosing identifiers in the preflight message.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM recipe_localization l
                    LEFT JOIN recipe_version v ON v.id = l.version_id AND v.recipe_id = l.recipe_id
                    WHERE v.id IS NULL
                ) THEN
                    RAISE EXCEPTION 'Existing recipe localizations have incompatible versions; review before migration.';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM recipe r
                    LEFT JOIN media_asset m ON m.id = r.cover_media_id AND m.uploader_id = r.author_id
                    WHERE r.cover_media_id IS NOT NULL AND m.id IS NULL
                ) THEN
                    RAISE EXCEPTION 'Existing recipe covers have incompatible owners; review before migration.';
                END IF;
            END;
            $$
            SQL);

        $this->addSql('ALTER TABLE recipe_version ADD CONSTRAINT uniq_recipe_version_identity_owner UNIQUE (id, recipe_id)');
        $this->addSql('ALTER TABLE recipe_localization ADD CONSTRAINT fk_recipe_localization_version_owner FOREIGN KEY (version_id, recipe_id) REFERENCES recipe_version (id, recipe_id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE recipe_localization DROP CONSTRAINT fk_recipe_localization_version, DROP CONSTRAINT fk_recipe_localization_recipe');

        $this->addSql('ALTER TABLE media_asset ADD CONSTRAINT uniq_media_asset_identity_owner UNIQUE (id, uploader_id)');
        // A cover is optional; deleting its asset must not erase the required recipe author.
        $this->addSql('ALTER TABLE recipe ADD CONSTRAINT fk_recipe_cover_media_owner FOREIGN KEY (cover_media_id, author_id) REFERENCES media_asset (id, uploader_id) ON DELETE SET NULL (cover_media_id)');
        $this->addSql('ALTER TABLE recipe DROP CONSTRAINT fk_recipe_cover_media');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recipe ADD CONSTRAINT fk_recipe_cover_media FOREIGN KEY (cover_media_id) REFERENCES media_asset (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE recipe DROP CONSTRAINT fk_recipe_cover_media_owner');
        $this->addSql('ALTER TABLE media_asset DROP CONSTRAINT uniq_media_asset_identity_owner');

        $this->addSql('ALTER TABLE recipe_localization ADD CONSTRAINT fk_recipe_localization_recipe FOREIGN KEY (recipe_id) REFERENCES recipe (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE recipe_localization ADD CONSTRAINT fk_recipe_localization_version FOREIGN KEY (version_id) REFERENCES recipe_version (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE recipe_localization DROP CONSTRAINT fk_recipe_localization_version_owner');
        $this->addSql('ALTER TABLE recipe_version DROP CONSTRAINT uniq_recipe_version_identity_owner');
    }
}
