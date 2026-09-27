<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Infrastructure\Persistence\Doctrine\DoctrineRecipeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DoctrineRecipeRepositoryTest extends KernelTestCase
{
    public function testRecipeIsPersistedAndReconstitutedWithStructuredContent(): void
    {
        self::bootKernel();

        $repository = new DoctrineRecipeRepository(
            self::getContainer()->get(EntityManagerInterface::class),
        );

        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $slug = Slug::fromString('tortilla-' . substr(str_replace('-', '', $id->value()), 0, 10));

        $version = RecipeVersion::draft(
            1,
            'Tortilla de patata',
            'Receta tradicional.',
            10,
            20,
            4,
            'easy',
        );
        $version->addIngredient(new RecipeIngredient('potato', '500', 'g', 'peladas', 1, false));
        $version->addIngredient(new RecipeIngredient('egg', '4', 'unit', null, 2, false));
        $version->addStep(new RecipeStep(1, 'Cocer las patatas.', 600));
        $version->addStep(new RecipeStep(2, 'Mezclar con huevo.', null, 180));

        $recipe = Recipe::create($id, $slug, 'editor-1', $version);
        $repository->save($recipe);

        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $loaded = $repository->get($id);

        self::assertNotNull($loaded);
        self::assertSame($slug->value(), $loaded->slug()->value());
        self::assertSame('editor-1', $loaded->authorId());
        self::assertCount(1, $loaded->versions());
        self::assertSame('Tortilla de patata', $loaded->versions()[0]->title());
        self::assertCount(2, $loaded->versions()[0]->ingredients());
        self::assertSame('500', $loaded->versions()[0]->ingredients()[0]->quantity());
        self::assertSame('Cocer las patatas.', $loaded->versions()[0]->steps()[0]->instruction());
    }
}
