<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229112700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index media assets by status and attempt age for bounded recovery.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_media_asset_status_updated_id ON media_asset (status, updated_at, id)');
        $this->addSql('DROP INDEX idx_media_asset_status');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_media_asset_status ON media_asset (status)');
        $this->addSql('DROP INDEX idx_media_asset_status_updated_id');
    }
}
