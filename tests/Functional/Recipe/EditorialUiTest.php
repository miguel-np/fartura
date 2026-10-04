<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class EditorialUiTest extends WebTestCase
{
    public function testEditorCanCreateAndPublishRecipeThroughUi(): void
    {
        $client = static::createClient();
        $user = $this->givenEditor();

        $crawler = $client->request('GET', '/es/acceder');
        $form = $crawler->selectButton('Acceder')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => 'correct-password',
        ]);
        $client->submit($form);

        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Nueva receta', $crawler->filterXPath('//h1')->text());

        $title = 'Empanada ' . bin2hex(random_bytes(4));
        $form = $crawler->selectButton('Guardar borrador')->form();
        $form['title'] = $title;
        $form['description'] = 'Empanada casera de bonito.';
        $form['prepMinutes'] = '30';
        $form['servings'] = '6';
        $form['ingredients[0][reference]'] = 'harina';
        $form['ingredients[0][quantity]'] = '500';
        $form['ingredients[0][unit]'] = 'g';
        $form['ingredients[1][reference]'] = 'bonito';
        $form['steps[0][instruction]'] = 'Amasar y estirar.';
        $form['steps[1][instruction]'] = 'Rellenar y hornear.';

        $client->submit($form);

        self::assertResponseRedirects('/es/editor/recetas', 303);

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $row = $connection->fetchAssociative(
            'SELECT r.id, v.status FROM recipe r INNER JOIN recipe_version v ON v.recipe_id = r.id WHERE v.title = :title',
            ['title' => $title],
        );

        self::assertNotFalse($row);
        self::assertSame('draft', $row['status']);

        $crawler = $client->request('GET', '/es/editor/recetas');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());

        $form = $crawler->selectButton('Publicar')->form();
        $client->submit($form);

        self::assertResponseRedirects('/es/editor/recetas', 303);

        $status = $connection->fetchOne(
            'SELECT status FROM recipe_version WHERE recipe_id = :id',
            ['id' => $row['id']],
        );

        self::assertSame('published', $status);
    }

    public function testEditorCannotPublishAnotherAuthorsRecipe(): void
    {
        $client = static::createClient();
        $attacker = $this->givenEditor();
        $owner = $this->givenEditor();
        $recipeId = Uuid::v7()->toRfc4122();
        $versionId = Uuid::v7()->toRfc4122();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'owned-by-another-' . substr(str_replace('-', '', $recipeId), 0, 10),
            'author_id' => $owner->getUserId(),
        ]);
        $connection->insert('recipe_version', [
            'id' => $versionId,
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'draft',
            'title' => 'Receta de otro autor',
        ]);

        $attackerRecipeId = Uuid::v7()->toRfc4122();
        $connection->insert('recipe', [
            'id' => $attackerRecipeId,
            'slug' => 'owned-by-attacker-' . substr(str_replace('-', '', $attackerRecipeId), -10),
            'author_id' => $attacker->getUserId(),
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $attackerRecipeId,
            'version_number' => 1,
            'status' => 'draft',
            'title' => 'Borrador del atacante',
        ]);

        $client->loginUser($attacker);

        $crawler = $client->request('GET', '/es/editor/recetas');
        $token = $crawler->filterXPath('//form[contains(@action, "/editor/recetas/") and contains(@action, "/publicar")]//input[@name="_token"]')->attr('value');
        self::assertNotNull($token);

        $client->request('POST', '/api/editor/recipes/' . $recipeId . '/publish');
        self::assertResponseStatusCodeSame(403);

        $client->request(
            'POST',
            '/api/editor/recipes/' . $recipeId . '/publish',
            [],
            [],
            ['HTTP_X_CSRF_TOKEN' => $token],
        );
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString(
            'another author',
            (string) $client->getResponse()->getContent(),
        );

        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/publicar', ['_token' => $token]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('draft', $connection->fetchOne('SELECT status FROM recipe_version WHERE id = :id', ['id' => $versionId]));
    }

    public function testAnonymousUserCannotAccessEditorialArea(): void
    {
        $client = static::createClient();

        $client->request('GET', '/es/editor/recetas');

        self::assertResponseRedirects('/es/acceder');
    }

    private function givenEditor(): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'editor-ui-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
            ['ROLE_EDITOR'],
        );
        $user->changePublicDisplayName('Editora de prueba');
        $user->changePasswordHash(password_hash('correct-password', PASSWORD_BCRYPT));

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
