<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261007120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add first-party product analytics events with bounded schema and retention support.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE product_analytics_event (
                id UUID NOT NULL,
                event_name VARCHAR(64) NOT NULL,
                schema_version SMALLINT NOT NULL,
                actor_type VARCHAR(16) NOT NULL,
                user_id UUID DEFAULT NULL,
                session_hash CHAR(64) NOT NULL,
                properties JSONB NOT NULL DEFAULT '{}'::jsonb,
                occurred_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id)
            )
        SQL);
        $this->addSql("ALTER TABLE product_analytics_event ADD CONSTRAINT chk_product_analytics_event_schema CHECK (schema_version = 1)");
        $this->addSql("ALTER TABLE product_analytics_event ADD CONSTRAINT chk_product_analytics_event_actor CHECK (actor_type IN ('anonymous', 'user'))");
        $this->addSql(<<<'SQL'
            ALTER TABLE product_analytics_event
            ADD CONSTRAINT chk_product_analytics_event_name
            CHECK (event_name IN (
                'recipe_impression',
                'recipe_opened',
                'homepage_recipe_clicked',
                'search_started',
                'search_no_results',
                'search_result_clicked',
                'autocomplete_selected',
                'favorite_added',
                'favorite_removed',
                'review_published',
                'related_recipe_clicked',
                'collection_entered',
                'collection_exited',
                'recipe_shared',
                'cooking_mode_started',
                'cooking_mode_exited',
                'cooking_step_completed'
            ))
        SQL);
        $this->addSql('CREATE INDEX idx_product_analytics_event_occurred_at ON product_analytics_event (occurred_at)');
        $this->addSql('CREATE INDEX idx_product_analytics_event_name_time ON product_analytics_event (event_name, occurred_at)');
        $this->addSql('CREATE INDEX idx_product_analytics_event_session_time ON product_analytics_event (session_hash, occurred_at)');
        $this->addSql('CREATE INDEX idx_product_analytics_event_user_time ON product_analytics_event (user_id, occurred_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE product_analytics_event');
    }
}
