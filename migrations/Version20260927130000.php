<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260927130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the versioned recipe aggregate tables.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE recipe (id UUID NOT NULL, slug VARCHAR(180) NOT NULL, author_id VARCHAR(180) NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_recipe_slug ON recipe (slug)');

        $this->addSql('CREATE TABLE recipe_version (id UUID NOT NULL, recipe_id UUID NOT NULL, version_number INT NOT NULL, status VARCHAR(24) NOT NULL, title VARCHAR(180) NOT NULL, description TEXT DEFAULT NULL, prep_minutes INT DEFAULT NULL, cook_minutes INT DEFAULT NULL, servings INT DEFAULT NULL, difficulty VARCHAR(32) DEFAULT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_recipe_version_number ON recipe_version (recipe_id, version_number)');
        $this->addSql('CREATE INDEX idx_recipe_version_recipe ON recipe_version (recipe_id)');
        $this->addSql('ALTER TABLE recipe_version ADD CONSTRAINT fk_recipe_version_recipe FOREIGN KEY (recipe_id) REFERENCES recipe (id) ON DELETE CASCADE');

        $this->addSql('CREATE TABLE recipe_ingredient (id UUID NOT NULL, version_id UUID NOT NULL, ingredient_reference VARCHAR(180) NOT NULL, quantity NUMERIC(12, 3) DEFAULT NULL, unit VARCHAR(40) NOT NULL, preparation TEXT DEFAULT NULL, position SMALLINT NOT NULL, optional BOOLEAN NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_recipe_ingredient_position ON recipe_ingredient (version_id, position)');
        $this->addSql('CREATE INDEX idx_recipe_ingredient_version ON recipe_ingredient (version_id)');
        $this->addSql('ALTER TABLE recipe_ingredient ADD CONSTRAINT fk_recipe_ingredient_version FOREIGN KEY (version_id) REFERENCES recipe_version (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE recipe_ingredient ADD CONSTRAINT chk_recipe_ingredient_quantity CHECK (quantity IS NULL OR quantity >= 0)');
        $this->addSql('ALTER TABLE recipe_ingredient ADD CONSTRAINT chk_recipe_ingredient_position CHECK (position > 0)');

        $this->addSql('CREATE TABLE recipe_step (id UUID NOT NULL, version_id UUID NOT NULL, position SMALLINT NOT NULL, instruction TEXT NOT NULL, duration_seconds INT DEFAULT NULL, temperature_celsius INT DEFAULT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_recipe_step_position ON recipe_step (version_id, position)');
        $this->addSql('CREATE INDEX idx_recipe_step_version ON recipe_step (version_id)');
        $this->addSql('ALTER TABLE recipe_step ADD CONSTRAINT fk_recipe_step_version FOREIGN KEY (version_id) REFERENCES recipe_version (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE recipe_step ADD CONSTRAINT chk_recipe_step_position CHECK (position > 0)');
        $this->addSql('ALTER TABLE recipe_step ADD CONSTRAINT chk_recipe_step_duration CHECK (duration_seconds IS NULL OR duration_seconds >= 0)');

        $this->addSql('ALTER TABLE recipe_version ADD CONSTRAINT chk_recipe_version_prep CHECK (prep_minutes IS NULL OR prep_minutes >= 0)');
        $this->addSql('ALTER TABLE recipe_version ADD CONSTRAINT chk_recipe_version_cook CHECK (cook_minutes IS NULL OR cook_minutes >= 0)');
        $this->addSql('ALTER TABLE recipe_version ADD CONSTRAINT chk_recipe_version_servings CHECK (servings IS NULL OR servings > 0)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE recipe_step');
        $this->addSql('DROP TABLE recipe_ingredient');
        $this->addSql('DROP TABLE recipe_version');
        $this->addSql('DROP TABLE recipe');
    }
}
