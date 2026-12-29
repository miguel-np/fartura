<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229143000 extends AbstractMigration
{
    private const array TABLES = [
        'recipe',
        'recipe_localization',
        'recipe_localized_slug',
        'recipe_version',
        'recipe_ingredient',
        'recipe_step',
        'recipe_review',
        'content_moderation',
    ];

    public function getDescription(): string
    {
        return 'Invalidate cached discovery cards transactionally on publication, rating and visibility changes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE discovery_cache_revision (slot SMALLINT PRIMARY KEY CHECK (slot BETWEEN 0 AND 63), revision UUID NOT NULL)');
        $this->addSql('INSERT INTO discovery_cache_revision SELECT n, gen_random_uuid() FROM generate_series(0, 63) n');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION invalidate_discovery_cache() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE discovery_cache_revision SET revision = gen_random_uuid() WHERE slot = pg_backend_pid() % 64;
                RETURN NULL;
            END;
            $$
            SQL);
        foreach (self::TABLES as $table) {
            $this->addSql("CREATE TRIGGER invalidate_discovery AFTER INSERT OR UPDATE OR DELETE OR TRUNCATE ON $table FOR EACH STATEMENT EXECUTE FUNCTION invalidate_discovery_cache()");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql("DROP TRIGGER invalidate_discovery ON $table");
        }
        $this->addSql('DROP FUNCTION invalidate_discovery_cache()');
        $this->addSql('DROP TABLE discovery_cache_revision');
    }
}
