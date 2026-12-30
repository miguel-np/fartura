<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Domain\Model\MediaAsset;
use App\Recipe\Application\RecipeCoverSelection;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Recipe\Infrastructure\Persistence\Doctrine\DoctrineRecipeCoverSelectionRepository;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class RecipeCoverSelectionTest extends KernelTestCase
{
    public function testPublisherCanStageAndApplyOnlyReadyOwnedMediaWithoutOverwritingConcurrentChanges(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $owner = new UserRecord(Uuid::v7()->toRfc4122(), 'cover-selection-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic', ['ROLE_EDITOR']);
        $foreign = new UserRecord(Uuid::v7()->toRfc4122(), 'cover-other-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic');
        $manager->persist($owner);
        $manager->persist($foreign);
        $manager->flush();

        $assets = $container->get(MediaAssetRepository::class);
        $original = $this->asset($owner->id(), true);
        $candidate = $this->asset($owner->id(), false);
        $other = $this->asset($owner->id(), true);
        $foreignAsset = $this->asset($foreign->id(), true);
        foreach ([$original, $candidate, $other, $foreignAsset] as $asset) {
            $assets->save($asset);
        }
        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $recipe = Recipe::create($recipeId, Slug::fromString('cover-selection-' . bin2hex(random_bytes(6))), $owner->id(), RecipeVersion::draft(1, 'Cover test'));
        $recipe->attachCoverMedia($original->id());
        $container->get(RecipeRepository::class)->save($recipe);

        $selection = new DoctrineRecipeCoverSelectionRepository($manager->getConnection());
        self::assertEquals(new RecipeCoverSelection($original->id(), null), $selection->read($recipeId, $owner->id()));
        self::assertNull($selection->read($recipeId, $foreign->id()));
        $initial = new RecipeCoverSelection($original->id(), null);
        self::assertFalse($selection->stage($recipeId, $owner->id(), $foreignAsset->id(), $initial));
        self::assertFalse($selection->stage($recipeId, $foreign->id(), $foreignAsset->id(), $initial));
        self::assertTrue($selection->stage($recipeId, $owner->id(), $candidate->id(), $initial));
        $staged = new RecipeCoverSelection($original->id(), $candidate->id());
        self::assertEquals($staged, $selection->read($recipeId, $owner->id()));
        self::assertFalse($selection->apply($recipeId, $owner->id(), $candidate->id(), $staged), 'Pending media must never replace a ready cover.');
        self::assertFalse($selection->stage($recipeId, $owner->id(), $other->id(), $initial), 'Stale tabs may not overwrite a candidate.');
        self::assertFalse($selection->apply($recipeId, $owner->id(), $other->id(), $staged), 'Only the staged object may be applied.');

        $candidate->markReady($this->variants($candidate->id()));
        $assets->save($candidate);
        self::assertTrue($selection->apply($recipeId, $owner->id(), $candidate->id(), $staged));
        $applied = new RecipeCoverSelection($candidate->id(), null);
        self::assertEquals($applied, $selection->read($recipeId, $owner->id()));
        self::assertFalse($selection->removeCover($recipeId, $owner->id(), $initial), 'Stale tabs may not remove the newer cover.');

        self::assertTrue($selection->stage($recipeId, $owner->id(), $other->id(), $applied));
        $otherStaged = new RecipeCoverSelection($candidate->id(), $other->id());
        self::assertTrue($selection->clearPending($recipeId, $owner->id(), $otherStaged));
        self::assertEquals($applied, $selection->read($recipeId, $owner->id()));
        self::assertTrue($selection->removeCover($recipeId, $owner->id(), $applied));
        self::assertEquals(new RecipeCoverSelection(null, null), $selection->read($recipeId, $owner->id()));
        self::assertNotNull($assets->get($candidate->id()), 'Removing the cover never deletes media.');

        $container->get(RecipeRepository::class)->softDelete($recipeId, $owner->id());
        self::assertNull($selection->read($recipeId, $owner->id()));
        self::assertFalse($selection->stage($recipeId, $owner->id(), $other->id(), new RecipeCoverSelection(null, null)));
    }

    private function asset(string $ownerId, bool $ready): MediaAsset
    {
        $id = Uuid::v7()->toRfc4122();
        $asset = MediaAsset::pending($id, $ownerId, 'synthetic/' . $id . '.png', 'image/png', 8, 8, 100);
        if ($ready) {
            $asset->markReady($this->variants($id));
        }
        return $asset;
    }

    /** @return array<string,array{path:string,width:int,height:int,bytes:int,mimeType:string}> */
    private function variants(string $id): array
    {
        return ['thumb' => ['path' => 'synthetic/' . $id . '.webp', 'width' => 8, 'height' => 8, 'bytes' => 100, 'mimeType' => 'image/webp']];
    }
}
