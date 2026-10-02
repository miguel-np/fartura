<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261002200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add email verification state and persisted single-use account security tokens.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD email_verified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT CURRENT_TIMESTAMP');

        $this->addSql('CREATE TABLE user_security_token (
            id UUID NOT NULL,
            user_id UUID NOT NULL,
            token_type VARCHAR(32) NOT NULL,
            token_hash VARCHAR(64) NOT NULL,
            expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
            revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
            PRIMARY KEY(id)
        )');
        $this->addSql('CREATE UNIQUE INDEX uniq_user_security_token_hash ON user_security_token (token_hash)');
        $this->addSql('CREATE INDEX idx_user_security_token_lookup ON user_security_token (token_type, token_hash)');
        $this->addSql('CREATE INDEX idx_user_security_token_user ON user_security_token (user_id, token_type)');
        $this->addSql('ALTER TABLE user_security_token ADD CONSTRAINT FK_USER_SECURITY_TOKEN_USER FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_security_token');
        $this->addSql('ALTER TABLE app_user DROP email_verified_at');
    }
}
