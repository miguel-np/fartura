<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

final class LocalizationPublicationConcurrencyTest extends KernelTestCase
{
    public function testLateDraftEditCannotUndoCommittedTranslationPublication(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $author = new UserRecord(Uuid::v7()->toRfc4122(), 'translation-race-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($author);
        $manager->flush();
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $slug = 'translation-race-gl-' . $id->value();
        $version = RecipeVersion::draft(1, 'Synthetic translation race');
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($id, Slug::fromString('translation-race-es-' . $id->value()), $author->id(), $version);
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $localizations = self::getContainer()->get(RecipeLocalizationRepository::class);
        $localizations->save(new RecipeLocalization(
            $id,
            1,
            'gl',
            Slug::fromString($slug),
            'Synthetic published translation',
            null,
            [['position' => 1, 'reference' => 'ingrediente', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Preparar.']],
        ));

        $name = 'translation-race-' . bin2hex(random_bytes(5));
        $observer = DriverManager::getConnection($connection->getParams());
        $process = new Process([PHP_BINARY, dirname(__DIR__, 5) . '/Support/localization-race-worker.php'], null, null, json_encode([
            'name' => $name, 'recipe' => $id->value(), 'slug' => $slug,
        ], JSON_THROW_ON_ERROR), 15);

        $connection->beginTransaction();
        try {
            $localizations->publish($id, 1, 'gl');
            $process->start();
            $deadline = microtime(true) + 5.0;
            $blocked = false;
            do {
                $blocked = false !== $observer->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name = :name AND wait_event_type = 'Lock'", ['name' => $name]);
                if ($blocked || !$process->isRunning()) {
                    break;
                }
                usleep(50_000);
            } while (microtime(true) < $deadline);
            self::assertTrue($blocked, 'A competing edit must wait for publication to finish.');
            $connection->commit();
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertSame("rejected\n", $process->getOutput());
            $published = $localizations->findPublishedBySlug('gl', $slug);
            self::assertNotNull($published);
            self::assertSame('Synthetic published translation', $published->title());
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $process->stop(1);
            $observer->close();
            $connection->delete('recipe', ['id' => $id->value()]);
            $connection->delete('app_user', ['id' => $author->id()]);
        }
    }
}
