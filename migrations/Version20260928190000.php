<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260928190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add encrypted TOTP state and recovery codes for administrator accounts.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD two_factor_secret JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE app_user ADD two_factor_recovery_codes JSON NOT NULL DEFAULT \'[]\'');
        $this->addSql('ALTER TABLE app_user ADD two_factor_enabled BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP two_factor_secret');
        $this->addSql('ALTER TABLE app_user DROP two_factor_recovery_codes');
        $this->addSql('ALTER TABLE app_user DROP two_factor_enabled');
    }
}
