<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229112600 extends AbstractMigration
{
    /** @var array<string, string> */
    private const array OWNED_TABLES = [
        'recipe' => 'author_id',
        'recipe_favorite' => 'user_id',
        'recipe_collection' => 'user_id',
        'recipe_review' => 'user_id',
        'content_report' => 'reporter_id',
        'media_asset' => 'uploader_id',
        'user_security_token' => 'user_id',
    ];

    public function getDescription(): string
    {
        return 'Prevent new records for inactive accounts, anonymize late analytics, and enforce valid cover references.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE FUNCTION fartura_require_active_owner() RETURNS trigger LANGUAGE plpgsql
            AS $$
            DECLARE
                owner_id uuid := (to_jsonb(NEW) ->> TG_ARGV[0])::uuid;
                owner_active boolean;
            BEGIN
                SELECT is_active INTO owner_active FROM app_user WHERE id = owner_id FOR KEY SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Referenced account does not exist.' USING ERRCODE = '23503';
                END IF;
                IF NOT owner_active THEN
                    RAISE EXCEPTION 'Account is unavailable.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        foreach (self::OWNED_TABLES as $table => $column) {
            $this->addSql(sprintf(
                "CREATE TRIGGER require_active_owner BEFORE INSERT OR UPDATE OF %s ON %s FOR EACH ROW EXECUTE FUNCTION fartura_require_active_owner('%s')",
                $column,
                $table,
                $column,
            ));
        }

        $this->addSql(<<<'SQL'
            CREATE FUNCTION fartura_anonymize_inactive_analytics() RETURNS trigger LANGUAGE plpgsql
            AS $$
            DECLARE
                owner_active boolean;
            BEGIN
                IF NEW.user_id IS NOT NULL THEN
                    SELECT is_active INTO owner_active FROM app_user WHERE id = NEW.user_id FOR KEY SHARE;
                    IF NOT COALESCE(owner_active, FALSE) THEN
                        NEW.user_id := NULL;
                        NEW.actor_type := 'anonymous';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        $this->addSql('CREATE TRIGGER anonymize_inactive_analytics BEFORE INSERT OR UPDATE OF user_id ON product_analytics_event FOR EACH ROW EXECUTE FUNCTION fartura_anonymize_inactive_analytics()');

        $this->addSql('UPDATE recipe r SET cover_media_id = NULL WHERE r.cover_media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media_asset m WHERE m.id = r.cover_media_id)');
        $this->addSql('ALTER TABLE recipe ADD CONSTRAINT fk_recipe_cover_media FOREIGN KEY (cover_media_id) REFERENCES media_asset (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recipe DROP CONSTRAINT fk_recipe_cover_media');
        $this->addSql('DROP TRIGGER anonymize_inactive_analytics ON product_analytics_event');
        $this->addSql('DROP FUNCTION fartura_anonymize_inactive_analytics()');
        foreach (self::OWNED_TABLES as $table => $column) {
            $this->addSql(sprintf('DROP TRIGGER require_active_owner ON %s', $table));
        }
        $this->addSql('DROP FUNCTION fartura_require_active_owner()');
    }
}
