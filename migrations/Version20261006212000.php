<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261006212000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add global content reports and moderation visibility state.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE content_report (
                id UUID NOT NULL,
                reporter_id UUID NOT NULL,
                target_type VARCHAR(32) NOT NULL,
                target_id UUID NOT NULL,
                reason VARCHAR(32) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'reported',
                resolved_by UUID DEFAULT NULL,
                resolution_note VARCHAR(2000) DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                resolved_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY(id),
                CONSTRAINT fk_content_report_reporter FOREIGN KEY (reporter_id) REFERENCES app_user (id),
                CONSTRAINT fk_content_report_resolved_by FOREIGN KEY (resolved_by) REFERENCES app_user (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_content_report_reporter_target ON content_report (reporter_id, target_type, target_id)');
        $this->addSql('CREATE INDEX idx_content_report_status_created ON content_report (status, created_at)');
        $this->addSql('CREATE INDEX idx_content_report_target ON content_report (target_type, target_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE content_moderation (
                target_type VARCHAR(32) NOT NULL,
                target_id UUID NOT NULL,
                visibility VARCHAR(16) NOT NULL DEFAULT 'visible',
                reason VARCHAR(32) DEFAULT NULL,
                moderated_by UUID DEFAULT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(target_type, target_id),
                CONSTRAINT fk_content_moderation_moderated_by FOREIGN KEY (moderated_by) REFERENCES app_user (id)
            )
        SQL);
        $this->addSql('CREATE INDEX idx_content_moderation_visibility ON content_moderation (target_type, visibility)');
        $this->addSql("ALTER TABLE content_report ADD CONSTRAINT chk_content_report_status CHECK (status IN ('reported', 'reviewing', 'resolved', 'rejected'))");
        $this->addSql("ALTER TABLE content_report ADD CONSTRAINT chk_content_report_reason CHECK (reason IN ('spam', 'abuse', 'offensive', 'impersonation', 'illegal', 'advertising', 'other'))");
        $this->addSql("ALTER TABLE content_moderation ADD CONSTRAINT chk_content_moderation_visibility CHECK (visibility IN ('visible', 'hidden'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE content_moderation');
        $this->addSql('DROP TABLE content_report');
    }
}
