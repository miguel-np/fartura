<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Recipe\Application\Query\HomeDiscoveryQuery;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class HomeVisibilityTest extends FunctionalWebTestCase
{
    public function testThePreferredLanguageIsChosenOnlyFromVisibleLocalizations(): void
    {
        $client = static::createClient();
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'home-fallback-' . bin2hex(random_bytes(6)) . '@example.test', 'placeholder');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $connection = $entityManager->getConnection();

        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $suffix = str_replace('-', '', $id->value());
        $esSlug = 'home-fallback-es-' . $suffix;
        $glSlug = 'home-fallback-gl-' . $suffix;
        $version = RecipeVersion::draft(1, 'Receta original en castellano');
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create($id, Slug::fromString($esSlug), $user->id(), $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $localizations = static::getContainer()->get(RecipeLocalizationRepository::class);
        $localizations->save(new RecipeLocalization(
            $id,
            1,
            'gl',
            Slug::fromString($glSlug),
            'Receita visible en galego',
            'Receita de proba.',
            [['position' => 1, 'reference' => 'ingrediente', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Preparar.']],
        ));
        $recipes->publish($recipe, 1, 'gl');
        $connection->executeStatement("UPDATE recipe_localization SET published_at = '2100-01-01', modified_at = '2100-01-01' WHERE recipe_id = :recipe", ['recipe' => $id->value()]);
        try {
            $discovery = static::getContainer()->get(HomeDiscoveryQuery::class);
            $visible = $discovery->find('es');
            $cards = array_filter([...$visible->latest, ...$visible->topRated, ...$visible->different], static fn($card): bool => $card->id === $id->value());
            self::assertCount(1, $cards);
            self::assertSame('es', array_values($cards)[0]->contentLocale);

            // Simulate an ineligible preferred localization whose slug still exists.
            $connection->executeStatement("UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :recipe AND locale = 'es'", ['recipe' => $id->value()]);
            $visible = $discovery->find('es');
            $cards = array_values(array_filter([...$visible->latest, ...$visible->topRated, ...$visible->different], static fn($card): bool => $card->id === $id->value()));
            self::assertCount(1, $cards);
            self::assertSame('gl', $cards[0]->contentLocale);
            self::assertSame($glSlug, $cards[0]->slug);

            $crawler = $client->request('GET', '/es');
            self::assertResponseIsSuccessful();
            $link = $crawler->selectLink('Receita visible en galego')->link();
            self::assertStringContainsString('content_locale=gl', $link->getUri());
            $client->click($link);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('h1', 'Receita visible en galego');

            $connection->executeStatement("UPDATE recipe_localization SET is_published = FALSE WHERE recipe_id = :recipe AND locale = 'gl'", ['recipe' => $id->value()]);
            $visible = $discovery->find('es');
            self::assertNotContains($id->value(), array_map(static fn($card): string => $card->id, [...$visible->latest, ...$visible->topRated, ...$visible->different]));
        } finally {
            $connection->executeStatement('UPDATE recipe SET deleted_at = CURRENT_TIMESTAMP WHERE id = :recipe', ['recipe' => $id->value()]);
        }
    }
}
