<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261011150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index recipe-scoped product analytics for private author engagement summaries.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_product_analytics_recipe_time
            ON product_analytics_event ((properties ->> 'recipe_id'), occurred_at)
            WHERE event_name IN (
                'recipe_impression',
                'recipe_opened',
                'favorite_added',
                'recipe_shared',
                'cooking_mode_started',
                'cooking_step_completed'
            )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_product_analytics_recipe_time');
    }
}
