<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261007140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track Messenger idempotency, attempts and correlated processing state.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE messenger_idempotency (
                idempotency_key VARCHAR(512) NOT NULL,
                message_class VARCHAR(255) NOT NULL,
                correlation_id UUID NOT NULL,
                attempt_id UUID NOT NULL,
                status VARCHAR(20) NOT NULL,
                attempts INT NOT NULL,
                locked_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                last_error VARCHAR(4000) DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(idempotency_key)
            )
        SQL);

        $this->addSql('CREATE INDEX idx_messenger_idempotency_status_lock ON messenger_idempotency (status, locked_until)');
        $this->addSql('CREATE UNIQUE INDEX uniq_messenger_idempotency_correlation ON messenger_idempotency (correlation_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE messenger_idempotency');
    }
}
