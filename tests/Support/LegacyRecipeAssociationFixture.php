<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use LogicException;

/** Isolates pre-migration read-defense fixtures in a transactional test schema. */
final class LegacyRecipeAssociationFixture
{
    /** @param callable(): void $assertions */
    public static function withLegacyLocalizationRelation(Connection $connection, callable $assertions): void
    {
        if ('test' !== ($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? null)) {
            throw new LogicException('Legacy association fixtures require the test environment.');
        }
        $connection->beginTransaction();
        try {
            // Restore the old pair of FKs only inside this transaction. No invalid row or schema change can commit.
            $connection->executeStatement('ALTER TABLE recipe_localization DROP CONSTRAINT fk_recipe_localization_version_owner');
            $connection->executeStatement('ALTER TABLE recipe_localization ADD CONSTRAINT fk_recipe_localization_recipe FOREIGN KEY (recipe_id) REFERENCES recipe (id) ON DELETE CASCADE');
            $connection->executeStatement('ALTER TABLE recipe_localization ADD CONSTRAINT fk_recipe_localization_version FOREIGN KEY (version_id) REFERENCES recipe_version (id) ON DELETE CASCADE');
            $assertions();
        } finally {
            if (!$connection->isTransactionActive()) {
                throw new LogicException('Legacy association fixture transaction was closed unexpectedly.');
            }
            $connection->rollBack();
        }
    }

    private function __construct() {}
}
