<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260927150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Community favorites, collections and moderated reviews.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE recipe_favorite (user_id UUID NOT NULL, recipe_id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(user_id, recipe_id))');
        $this->addSql('CREATE INDEX idx_favorite_recipe ON recipe_favorite (recipe_id)');
        $this->addSql('CREATE TABLE recipe_collection (id UUID NOT NULL, user_id UUID NOT NULL, name VARCHAR(120) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX idx_collection_user ON recipe_collection (user_id)');
        $this->addSql('CREATE TABLE recipe_collection_item (collection_id UUID NOT NULL, recipe_id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(collection_id, recipe_id))');
        $this->addSql('CREATE INDEX idx_collection_item_recipe ON recipe_collection_item (recipe_id)');
        $this->addSql('CREATE TABLE recipe_review (id UUID NOT NULL, user_id UUID NOT NULL, recipe_id UUID NOT NULL, rating SMALLINT NOT NULL, body TEXT DEFAULT NULL, status VARCHAR(20) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX idx_review_recipe_status ON recipe_review (recipe_id, status)');
        $this->addSql('ALTER TABLE recipe_favorite ADD CONSTRAINT fk_favorite_user FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recipe_favorite ADD CONSTRAINT fk_favorite_recipe FOREIGN KEY (recipe_id) REFERENCES recipe (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recipe_collection ADD CONSTRAINT fk_collection_user FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recipe_collection_item ADD CONSTRAINT fk_collection FOREIGN KEY (collection_id) REFERENCES recipe_collection (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recipe_collection_item ADD CONSTRAINT fk_collection_recipe FOREIGN KEY (recipe_id) REFERENCES recipe (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recipe_review ADD CONSTRAINT fk_review_user FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recipe_review ADD CONSTRAINT fk_review_recipe FOREIGN KEY (recipe_id) REFERENCES recipe (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE recipe_review ADD CONSTRAINT chk_review_rating CHECK (rating BETWEEN 1 AND 5)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE recipe_review');
        $this->addSql('DROP TABLE recipe_collection_item');
        $this->addSql('DROP TABLE recipe_collection');
        $this->addSql('DROP TABLE recipe_favorite');
    }
}
