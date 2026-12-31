<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class SingleRecipePublisherAccessTest extends FunctionalWebTestCase
{
    /** @return iterable<string, array{list<string>, string}> */
    public static function deniedIdentities(): iterable
    {
        yield 'reader' => [[], 'other'];
        yield 'other editor' => [['ROLE_EDITOR'], 'other'];
        yield 'moderator' => [['ROLE_ADMIN'], 'other'];
        yield 'designated without editorial role' => [[], 'self'];
        yield 'unconfigured editor' => [['ROLE_EDITOR'], ''];
        yield 'malformed publisher id' => [['ROLE_EDITOR'], 'malformed'];
    }

    /** @param list<string> $roles */
    #[DataProvider('deniedIdentities')]
    public function testNonPublisherCannotReadOrDirectlyMutateEditorialRoutes(array $roles, string $designation): void
    {
        $actorId = Uuid::v7()->toRfc4122();
        $configured = match ($designation) {
            'self' => $actorId,
            'other' => Uuid::v7()->toRfc4122(),
            default => $designation,
        };
        $previousEnv = $_ENV['FARTURA_PUBLISHER_USER_ID'] ?? null;
        $previousServer = $_SERVER['FARTURA_PUBLISHER_USER_ID'] ?? null;
        $_ENV['FARTURA_PUBLISHER_USER_ID'] = $configured;
        $_SERVER['FARTURA_PUBLISHER_USER_ID'] = $configured;
        try {
            $client = static::createClient();
            $client->disableReboot();
            $actor = $this->user($actorId, $roles);
            if ('other' === $designation) {
                $this->user($configured, ['ROLE_EDITOR']);
            }
            $id = $this->draft($actor);
            if ($actor->isAdmin()) {
                $this->loginVerifiedAdmin($client, $actor);
            } else {
                $client->loginUser($actor);
            }
            $client->request('GET', '/es');
            $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $title = 'Unauthorized synthetic creation ' . bin2hex(random_bytes(5));
            $requests = [
                ['GET', '/es/editor/recetas', null, []],
                ['GET', '/gl/editor/receitas/nova', null, []],
                ['GET', '/es/editor/recetas/' . $id . '/editar', null, []],
                ['GET', '/gl/editor/receitas/' . $id . '/traducion/gl', null, []],
                ['POST', '/es/editor/recetas/nueva', 'editorial_recipe', ['title' => $title]],
                ['POST', '/es/editor/recetas/' . $id . '/publicar', 'editorial_recipe_publish', ['version' => '1']],
                ['POST', '/es/editor/recetas/' . $id . '/editar', 'editorial_recipe_edit_' . $id, ['title' => $title]],
                ['POST', '/gl/editor/receitas/' . $id . '/traducion/gl', 'editorial_translation_' . $id . '_gl', ['title' => $title]],
                ['POST', '/gl/editor/receitas/' . $id . '/traducion/gl/publicar', 'editorial_translation_publish_' . $id . '_gl', []],
                ['POST', '/es/editor/recetas/' . $id . '/eliminar', 'editorial_recipe_delete_' . $id, []],
            ];
            $statuses = [];
            foreach ($requests as [$method, $path, $csrf, $body]) {
                $client->request($method, $path, null === $csrf ? $body : $body + ['_token' => $this->token($client, $csrf)]);
                $statuses[$method . ' ' . $path] = $client->getResponse()->getStatusCode();
            }
            $json = json_encode(['title' => $title, 'ingredients' => [['reference' => 'patata', 'quantity' => '1', 'unit' => 'ud']], 'steps' => [['instruction' => 'Cocinar.']]], JSON_THROW_ON_ERROR);
            $client->request('POST', '/api/editor/recipes', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token($client, 'editor_recipe_create')], content: $json);
            $statuses['POST recipe API'] = $client->getResponse()->getStatusCode();
            $client->request('POST', '/api/editor/recipes', server: ['CONTENT_TYPE' => 'application/json'], content: '{');
            $statuses['Malformed JSON before authorization'] = $client->getResponse()->getStatusCode();
            $apiPath = '/api/editor/recipes/' . $id;
            $client->request('POST', $apiPath . '/publish', server: ['HTTP_X_CSRF_TOKEN' => $this->token($client, 'editorial_recipe_publish')]);
            $statuses['POST publish API'] = $client->getResponse()->getStatusCode();
            $client->request('PUT', $apiPath . '/translations/gl', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token($client, 'editor_recipe_translation_save')], content: json_encode(['title' => $title], JSON_THROW_ON_ERROR));
            $statuses['PUT translation API'] = $client->getResponse()->getStatusCode();
            $client->request('POST', $apiPath . '/translations/gl/publish', server: ['HTTP_X_CSRF_TOKEN' => $this->token($client, 'editor_recipe_translation_publish')]);
            $statuses['POST translation publish API'] = $client->getResponse()->getStatusCode();
            $client->request('PUT', $apiPath . '/cover', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['mediaAssetId' => Uuid::v7()->toRfc4122()], JSON_THROW_ON_ERROR));
            $statuses['PUT cover API'] = $client->getResponse()->getStatusCode();
            $client->request('POST', '/api/editor/media');
            $statuses['POST media API'] = $client->getResponse()->getStatusCode();
            $client->request('DELETE', '/api/editor/recipes/' . $id . '/cover');
            $statuses['DELETE cover API'] = $client->getResponse()->getStatusCode();
            self::assertSame(array_fill_keys(array_keys($statuses), 403), $statuses);
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_version WHERE title = :title', ['title' => $title]));
            self::assertSame('draft', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id', ['id' => $id]));
            self::assertNull($connection->fetchOne('SELECT deleted_at FROM recipe WHERE id = :id', ['id' => $id]));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_localization WHERE recipe_id = :id AND locale = :locale', ['id' => $id, 'locale' => 'gl']));
            self::assertNull($connection->fetchOne('SELECT cover_media_id FROM recipe WHERE id = :id', ['id' => $id]));
            $client->request('GET', '/editor/recetas');
            self::assertResponseRedirects('/es/editor/recetas', 301);
            $client->followRedirect();
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/es/colecciones');
            self::assertResponseIsSuccessful();
            $client->request('GET', '/es/perfil');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('a[href^="/es/editor/recetas"]');
            self::assertSelectorTextContains('label[for="public-name"] ~ .hint', 'Este nombre identifica tus aportaciones');
            if ($actor->isAdmin()) {
                $client->request('GET', '/es/admin');
                self::assertResponseIsSuccessful();
                self::assertSelectorExists('a[href="/es/admin/denuncias"]');
                self::assertSelectorNotExists('a[href^="/es/editor/recetas"]');
            }
        } finally {
            if (null === $previousEnv) {
                unset($_ENV['FARTURA_PUBLISHER_USER_ID']);
            } else {
                $_ENV['FARTURA_PUBLISHER_USER_ID'] = $previousEnv;
            }
            if (null === $previousServer) {
                unset($_SERVER['FARTURA_PUBLISHER_USER_ID']);
            } else {
                $_SERVER['FARTURA_PUBLISHER_USER_ID'] = $previousServer;
            }
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function publisherRoles(): iterable
    {
        yield 'editorial account' => [[]];
        yield 'admin with explicit editorial role' => [['ROLE_ADMIN']];
    }

    /** @param list<string> $roles */
    #[DataProvider('publisherRoles')]
    public function testDesignatedPublisherCanCreatePublishTranslateAndManageOnlyTheirOwnRecipe(array $roles): void
    {
        $id = Uuid::v7()->toRfc4122();
        $previousEnv = $_ENV['FARTURA_PUBLISHER_USER_ID'] ?? null;
        $previousServer = $_SERVER['FARTURA_PUBLISHER_USER_ID'] ?? null;
        $_ENV['FARTURA_PUBLISHER_USER_ID'] = $id;
        $_SERVER['FARTURA_PUBLISHER_USER_ID'] = $id;
        try {
            $client = static::createClient();
            $client->disableReboot();
            $author = $this->user($id, $roles);
            $command = new CommandTester((new Application($client->getKernel()))->find('app:user:editorial-role'));
            $confirmation = ['uuid' => $id, '--confirm' => $id];
            $command->execute(['action' => 'grant'] + $confirmation);
            $command->assertCommandIsSuccessful();
            self::assertSame(['ROLE_USER', ...$roles, 'ROLE_EDITOR'], $author->getRoles());
            $other = $this->user(Uuid::v7()->toRfc4122(), ['ROLE_EDITOR']);
            $ownDraft = $this->draft($author);
            $foreignDraft = $this->draft($other);
            $foreignPublished = $this->draft($other);
            $recipes = static::getContainer()->get(RecipeRepository::class);
            $legacy = $recipes->get(RecipeId::fromString($foreignPublished));
            self::assertNotNull($legacy);
            $legacy->publishVersion(1);
            $recipes->publish($legacy, 1, 'es');
            if ($author->isAdmin()) {
                $this->loginVerifiedAdmin($client, $author);
            } else {
                $client->loginUser($author);
            }
            $client->request('GET', '/es/editor/recetas');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('a[href="/es/editor/recetas/' . $ownDraft . '/editar"]');
            self::assertSelectorNotExists('a[href="/es/editor/recetas/' . $foreignDraft . '/editar"]');
            $client->request('GET', '/gl/editor/receitas/nova');
            self::assertResponseIsSuccessful();
            $client->request('GET', '/es/editor/recetas/' . $foreignDraft . '/editar');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/api/editor/recipes/' . $foreignDraft . '/publish', server: ['HTTP_X_CSRF_TOKEN' => $this->token($client, 'editorial_recipe_publish')]);
            self::assertResponseStatusCodeSame(404);

            $title = 'Designated recipe ' . bin2hex(random_bytes(5));
            $json = json_encode(['title' => $title, 'ingredients' => [['reference' => 'patata', 'quantity' => '1', 'unit' => 'ud']], 'steps' => [['instruction' => 'Cocinar.']]], JSON_THROW_ON_ERROR);
            $client->request('POST', '/api/editor/recipes', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token($client, 'editor_recipe_create')], content: $json);
            self::assertResponseStatusCodeSame(201);
            $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $recipeId = $payload['id'];
            $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
            self::assertSame($author->id(), $connection->fetchOne('SELECT author_id::text FROM recipe WHERE id = :id', ['id' => $recipeId]));
            $client->request('POST', '/api/editor/recipes/' . $recipeId . '/publish', server: ['HTTP_X_CSRF_TOKEN' => $this->token($client, 'editorial_recipe_publish')]);
            self::assertResponseIsSuccessful();
            self::assertSame('published', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id', ['id' => $recipeId]));
            $translation = '/api/editor/recipes/' . $recipeId . '/translations/gl';
            $translationJson = json_encode(['title' => 'Receita galega ' . $recipeId, 'ingredients' => [['reference' => 'pataca']], 'steps' => [['instruction' => 'Cociñar.']]], JSON_THROW_ON_ERROR);
            $client->request('PUT', $translation, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token($client, 'editor_recipe_translation_save')], content: $translationJson);
            self::assertResponseStatusCodeSame(201);
            $client->request('POST', $translation . '/publish', server: ['HTTP_X_CSRF_TOKEN' => $this->token($client, 'editor_recipe_translation_publish')]);
            self::assertResponseIsSuccessful();
            self::assertTrue((bool) $connection->fetchOne("SELECT is_published FROM recipe_localization WHERE recipe_id = :id AND locale = 'gl'", ['id' => $recipeId]));
            self::assertSame('draft', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id', ['id' => $foreignDraft]));
            $client->request('GET', '/es/recetas/legacy-' . $foreignPublished);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('h1', 'Legacy synthetic draft');
            self::assertSame('published', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id', ['id' => $foreignPublished]));
            $client->request('GET', '/es/perfil');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('a[href="/es/editor/recetas"]');
            if ($author->isAdmin()) {
                $client->request('GET', '/es/admin');
                self::assertResponseIsSuccessful();
                self::assertSelectorExists('a[href="/es/editor/recetas"]');
            }

            $command->execute(['action' => 'revoke'] + $confirmation);
            $command->assertCommandIsSuccessful();
            $client->request('GET', '/es/editor/recetas');
            self::assertResponseRedirects();
            self::assertSame($id, $connection->fetchOne('SELECT author_id::text FROM recipe WHERE id = :id', ['id' => $recipeId]));
            self::assertSame('published', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id', ['id' => $recipeId]));
        } finally {
            if (null === $previousEnv) {
                unset($_ENV['FARTURA_PUBLISHER_USER_ID']);
            } else {
                $_ENV['FARTURA_PUBLISHER_USER_ID'] = $previousEnv;
            }
            if (null === $previousServer) {
                unset($_SERVER['FARTURA_PUBLISHER_USER_ID']);
            } else {
                $_SERVER['FARTURA_PUBLISHER_USER_ID'] = $previousServer;
            }
        }
    }

    /** @param list<string> $roles */
    private function user(string $id, array $roles): UserRecord
    {
        $user = new UserRecord($id, 'publisher-policy-' . bin2hex(random_bytes(5)) . '@example.test', 'placeholder', $roles);
        $user->changePublicDisplayName('Synthetic author');
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function draft(UserRecord $user): string
    {
        $id = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $version = RecipeVersion::draft(1, 'Legacy synthetic draft');
        $version->addIngredient(new RecipeIngredient('patata', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Cocinar.'));
        static::getContainer()->get(RecipeRepository::class)->save(Recipe::create($id, Slug::fromString('legacy-' . $id->value()), $user->id(), $version));

        return $id->value();
    }

    private function token(KernelBrowser $client, string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $session = $client->getSession();
        $session->set('_csrf/' . $id, $token);
        $session->save();

        return $token;
    }
}
