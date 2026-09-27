<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use RuntimeException;

final class Version20260927160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enforce recipe authorship integrity and unique published version invariants.';
    }

    public function up(Schema $schema): void
    {
        $unresolvedAuthors = (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
             FROM recipe r
             LEFT JOIN app_user u
               ON r.author_id = u.email OR r.author_id = u.id::text
             WHERE u.id IS NULL'
        );

        if ($unresolvedAuthors > 0) {
            throw new RuntimeException(
                sprintf(
                    'Cannot migrate %d recipe authors to stable user UUIDs. Create or migrate the corresponding users before applying this migration.',
                    $unresolvedAuthors,
                )
            );
        }

        $this->addSql('ALTER TABLE recipe ADD COLUMN author_id_uuid UUID DEFAULT NULL');

        $this->addSql(
            'UPDATE recipe r
             SET author_id_uuid = u.id
             FROM app_user u
             WHERE r.author_id = u.email OR r.author_id = u.id::text'
        );

        $this->addSql('ALTER TABLE recipe DROP COLUMN author_id');
        $this->addSql('ALTER TABLE recipe RENAME COLUMN author_id_uuid TO author_id');
        $this->addSql('ALTER TABLE recipe ALTER COLUMN author_id SET NOT NULL');
        $this->addSql('ALTER TABLE recipe ADD CONSTRAINT fk_recipe_author FOREIGN KEY (author_id) REFERENCES app_user (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX idx_recipe_author ON recipe (author_id)');

        $this->addSql(
            "CREATE UNIQUE INDEX uniq_recipe_version_published
             ON recipe_version (recipe_id)
             WHERE status = 'published'"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS uniq_recipe_version_published');
        $this->addSql('ALTER TABLE recipe DROP CONSTRAINT IF EXISTS fk_recipe_author');
        $this->addSql('DROP INDEX IF EXISTS idx_recipe_author');
        $this->addSql('ALTER TABLE recipe ADD COLUMN author_id_legacy VARCHAR(180) DEFAULT NULL');
        $this->addSql('UPDATE recipe r SET author_id_legacy = u.email FROM app_user u WHERE u.id = r.author_id');
        $this->addSql('DROP COLUMN author_id');
        $this->addSql('ALTER TABLE recipe RENAME COLUMN author_id_legacy TO author_id');
        $this->addSql('ALTER TABLE recipe ALTER COLUMN author_id SET NOT NULL');
        $this->addSql('CREATE INDEX idx_recipe_author ON recipe (author_id)');
    }
}
