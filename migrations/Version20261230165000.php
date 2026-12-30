<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230165000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist an optional owner-scoped pending recipe cover independently of the visible cover.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recipe ADD pending_cover_media_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_recipe_pending_cover_media ON recipe (pending_cover_media_id)');
        $this->addSql('ALTER TABLE recipe ADD CONSTRAINT fk_recipe_pending_cover_media_owner FOREIGN KEY (pending_cover_media_id, author_id) REFERENCES media_asset (id, uploader_id) ON DELETE SET NULL (pending_cover_media_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recipe DROP CONSTRAINT fk_recipe_pending_cover_media_owner');
        $this->addSql('DROP INDEX idx_recipe_pending_cover_media');
        $this->addSql('ALTER TABLE recipe DROP pending_cover_media_id');
    }
}
