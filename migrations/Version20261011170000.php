<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261011170000 extends AbstractMigration
{
    private const EVENT_NAMES = <<<'SQL'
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
        SQL;

    public function getDescription(): string
    {
        return 'Allow author profile opens and recipe clicks in the product analytics event constraint.';
    }

    public function up(Schema $schema): void
    {
        $this->replaceEventConstraint(self::EVENT_NAMES . ", 'author_profile_opened', 'author_recipe_clicked'");
    }

    public function down(Schema $schema): void
    {
        // Refuse to restore the older constraint if it would invalidate existing events.
        $this->replaceEventConstraint(self::EVENT_NAMES);
    }

    private function replaceEventConstraint(string $eventNames): void
    {
        $this->addSql('ALTER TABLE product_analytics_event DROP CONSTRAINT chk_product_analytics_event_name');
        $this->addSql('ALTER TABLE product_analytics_event ADD CONSTRAINT chk_product_analytics_event_name CHECK (event_name IN (' . $eventNames . '))');
    }
}
