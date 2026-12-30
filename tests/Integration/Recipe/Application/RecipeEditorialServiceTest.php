<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Application;

use App\Recipe\Application\RecipeDraftInput;
use App\Recipe\Application\RecipeEditorialAccessDenied;
use App\Recipe\Application\RecipeEditorialActor;
use App\Recipe\Application\RecipeEditorialService;
use App\Recipe\Application\RecipeLocalizationFactory;
use App\Recipe\Application\RecipeSlugGenerator;
use App\Recipe\Application\RecipeTranslationInput;
use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Exception\RecipeVersionConflict;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class RecipeEditorialServiceTest extends KernelTestCase
{
    public function testOwnerCanCreateEditPublishAndTranslateThroughSharedUseCases(): void
    {
        self::bootKernel();
        self::assertTrue(class_exists(RecipeEditorialService::class), 'Editorial mutations need a shared application service.');
        $service = $this->service();
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $localizations = self::getContainer()->get(RecipeLocalizationRepository::class);
        $actor = new RecipeEditorialActor($this->user()->id(), false);

        $draft = $service->create($actor, $this->input('Synthetic draft'));
        $stored = $recipes->get($draft->id());
        self::assertNotNull($stored);
        self::assertSame($actor->userId, $stored->authorId());
        self::assertNull($stored->publishedVersion());
        self::assertSame(1, count($stored->versions()));

        $service->appendVersion($actor, $stored, 1, $this->input('Synthetic second version'), true);
        $updated = $recipes->get($draft->id());
        self::assertNotNull($updated);
        self::assertCount(2, $updated->versions());
        $version = $updated->publishedVersion();
        self::assertNotNull($version);
        self::assertSame(2, $version->versionNumber());
        self::assertSame('Synthetic second version', $version->title());

        $translation = $service->saveTranslation($actor, $updated, $version->versionNumber(), 'gl', $this->translation('Receita sintética'));
        self::assertFalse($translation->isPublished());
        self::assertNull($localizations->findPublishedBySlug('gl', $translation->slug()->value()));
        $service->publishTranslation($actor, $updated, $version->versionNumber(), 'gl');
        $public = $localizations->findPublishedBySlug('gl', $translation->slug()->value());
        self::assertNotNull($public);
        self::assertSame('Receita sintética', $public->title());
    }

    public function testServiceRejectsForeignActorAndPreservesOptimisticRevision(): void
    {
        self::bootKernel();
        self::assertTrue(class_exists(RecipeEditorialService::class), 'Editorial mutations need a shared application service.');
        $service = $this->service();
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $owner = new RecipeEditorialActor($this->user()->id(), false);
        $outsider = new RecipeEditorialActor($this->user()->id(), false);
        $editor = new RecipeEditorialActor($outsider->userId, true);
        $recipe = $service->create($owner, $this->input('Synthetic private draft'));
        $before = $recipes->get($recipe->id());
        $stale = $recipes->get($recipe->id());
        self::assertNotNull($before);
        self::assertNotNull($stale);
        $draftVersion = $before->versions()[0];

        foreach ([
            fn() => $service->appendVersion($outsider, $before, 1, $this->input('Unauthorized draft')),
            fn() => $service->publishPrimary($outsider, $before, 1),
            fn() => $service->saveTranslation($outsider, $before, $draftVersion->versionNumber(), 'gl', $this->translation('Non permitida')),
            fn() => $service->publishTranslation($outsider, $before, $draftVersion->versionNumber(), 'gl'),
        ] as $mutation) {
            try {
                $mutation();
                self::fail('A foreign actor cannot mutate a recipe.');
            } catch (RecipeEditorialAccessDenied) {
                self::assertSame(RecipeStatus::Draft, $draftVersion->status());
            }
        }

        $service->appendVersion($editor, $before, 1, $this->input('Catalogue change'));
        try {
            $service->appendVersion($owner, $stale, 1, $this->input('Stale edit'));
            self::fail('A stale editor cannot append another version of the same revision.');
        } catch (RecipeVersionConflict $exception) {
            self::assertSame(2, $exception->currentVersion);
        }

        $fresh = $recipes->get($recipe->id());
        self::assertNotNull($fresh);
        self::assertCount(2, $fresh->versions());
        self::assertSame('Catalogue change', $fresh->versions()[1]->title());
        $service->publishPrimary($editor, $fresh, 2);
        self::assertSame(2, $recipes->get($recipe->id())?->publishedVersion()?->versionNumber());
    }

    public function testSaveAndPublishUsesCurrentTextAndRejectsAnObsoleteSource(): void
    {
        self::bootKernel();
        $service = $this->service();
        $recipes = self::getContainer()->get(RecipeRepository::class);
        $localizations = self::getContainer()->get(RecipeLocalizationRepository::class);
        $actor = new RecipeEditorialActor($this->user()->id(), false);
        $recipe = $service->create($actor, $this->input('Synthetic translation source'), true);
        $stored = $recipes->get($recipe->id());
        self::assertNotNull($stored);
        $draft = $service->saveTranslation($actor, $stored, 1, 'gl', $this->translation('Receita gardada'));
        $service->saveAndPublishTranslation($actor, $stored, 1, 'gl', $this->translation('Receita actualizada'));
        $public = $localizations->findPublishedBySlug('gl', $draft->slug()->value());
        self::assertNotNull($public);
        self::assertSame('Receita actualizada', $public->title());

        $stale = $recipes->get($recipe->id());
        self::assertNotNull($stale);
        $service->appendVersion($actor, $stored, 1, $this->input('Synthetic newer source'));
        try {
            $service->saveTranslation($actor, $stale, 1, 'gl', $this->translation('Receita obsoleta'));
            self::fail('A stale source cannot be translated after a concurrent revision.');
        } catch (RecipeVersionConflict $exception) {
            self::assertSame(2, $exception->currentVersion);
        }
        self::assertNull($localizations->findForVersionAndLocale($recipe->id(), 2, 'gl'));
    }

    private function service(): RecipeEditorialService
    {
        $container = self::getContainer();

        return new RecipeEditorialService(
            $container->get(RecipeRepository::class),
            $container->get(RecipeVersionFactory::class),
            $container->get(RecipeLocalizationFactory::class),
            $container->get(RecipeSlugGenerator::class),
        );
    }

    private function user(): UserRecord
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'editorial-service-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function input(string $title): RecipeDraftInput
    {
        return RecipeDraftInput::fromArray([
            'title' => $title,
            'ingredients' => [['reference' => 'patata', 'quantity' => 1, 'unit' => 'ud']],
            'steps' => [['instruction' => 'Preparar.']],
        ]);
    }

    private function translation(string $title): RecipeTranslationInput
    {
        return RecipeTranslationInput::fromArray([
            'title' => $title,
            'ingredients' => [['reference' => 'pataca']],
            'steps' => [['instruction' => 'Preparar.']],
        ]);
    }
}
