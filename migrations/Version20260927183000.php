<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260927183000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add private media assets and asynchronous image processing state.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE media_asset (
                id UUID NOT NULL,
                uploader_id UUID NOT NULL,
                original_path VARCHAR(512) NOT NULL,
                mime_type VARCHAR(64) NOT NULL,
                width INT NOT NULL,
                height INT NOT NULL,
                byte_size INT NOT NULL,
                status VARCHAR(20) NOT NULL,
                variants JSON NOT NULL,
                failure_reason VARCHAR(2000) DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id),
                CONSTRAINT fk_media_asset_uploader
                    FOREIGN KEY (uploader_id) REFERENCES app_user (id) ON DELETE CASCADE
            )
        SQL);
        $this->addSql('CREATE INDEX idx_media_asset_uploader ON media_asset (uploader_id)');
        $this->addSql('CREATE INDEX idx_media_asset_status ON media_asset (status)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE media_asset');
    }
}
