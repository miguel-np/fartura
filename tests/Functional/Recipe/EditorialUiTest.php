<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recipe;

use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

final class EditorialUiTest extends FunctionalWebTestCase
{
    public function testOnlyAuthorEditorUsesEditorialNotCommunityHeading(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenEditor());
        foreach ([['/es/editor/recetas', 'Espacio editorial'], ['/gl/editor/receitas/nova', 'Espazo editorial']] as [$path, $label]) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.backoffice__eyebrow', $label);
        }
    }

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
        $nonce = $crawler->filter('script[type="importmap"]')->attr('nonce');
        self::assertNotNull($nonce);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9+\/]{32}$/D', $nonce);
        self::assertStringContainsString("'nonce-" . $nonce . "'", (string) $client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringNotContainsString("'unsafe-inline'", (string) $client->getResponse()->headers->get('Content-Security-Policy'));
        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        self::assertNotSame($nonce, $crawler->filter('script[type="importmap"]')->attr('nonce'));

        $title = 'Empanada ' . bin2hex(random_bytes(4));
        $form = $crawler->selectButton('Guardar borrador')->form();
        $form['title'] = $title;
        $form['description'] = 'Empanada casera de bonito.';
        $form['prepMinutes'] = '30';
        $form['servings'] = '6';
        $form['ingredients[0][reference]'] = 'harina';
        $form['ingredients[0][quantity]'] = '500';
        $form['ingredients[0][unit]'] = 'g';
        $form['steps[0][instruction]'] = 'Amasar y estirar.';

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

        $form = $crawler->filterXPath('//tr[td[normalize-space(.) = "' . $title . '"]]//form[contains(@action, "/publicar")]')->form();
        $client->submit($form);

        self::assertResponseRedirects('/es/editor/recetas', 303);

        $status = $connection->fetchOne(
            'SELECT status FROM recipe_version WHERE recipe_id = :id',
            ['id' => $row['id']],
        );

        self::assertSame('published', $status);
    }

    public function testPublisherCanSaveAnIncompleteDraft(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenEditor());

        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#recipe-slug'));

        $title = 'Borrador incompleto ' . bin2hex(random_bytes(4));
        $form = $crawler->selectButton('Guardar borrador')->form();
        $form['title'] = $title;
        $client->submit($form);

        self::assertResponseRedirects('/es/editor/recetas', 303);
        $status = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT status FROM recipe_version WHERE title = :title',
            ['title' => $title],
        );

        self::assertSame('draft', $status);
    }

    public function testMalformedNumericFormInputIsRejectedWithoutSilentlyCreatingADraft(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenEditor());
        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        self::assertNotNull($token);
        $title = 'Número inválido ' . bin2hex(random_bytes(6));
        $client->request('POST', '/es/editor/recetas/nueva', [
            '_token' => $token,
            'intent' => 'draft',
            'title' => $title,
            'prepMinutes' => 'no es un número',
            'description' => 'Descripción válida conservable.',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Descripción válida conservable.', (string) $client->getResponse()->getContent());
        self::assertSame(0, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM recipe_version WHERE title = :title',
            ['title' => $title],
        ));
    }

    public function testHtmlQuantitySupportsLocalDecimalAndRejectsAmbiguousInputWithoutWriting(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenEditor());
        $path = '/es/editor/recetas/nueva';
        $crawler = $client->request('GET', $path);
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        self::assertNotNull($token);
        $title = 'Cantidad local ' . bin2hex(random_bytes(6));
        $form = ['_token' => $token, 'intent' => 'draft', 'title' => $title, 'ingredients' => [['reference' => 'harina', 'quantity' => '1.2,3', 'unit' => 'kg']], 'steps' => [['instruction' => 'Mezclar.']]];
        $client->request('POST', $path, $form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="ingredients[0][quantity]"][aria-invalid="true"]');
        self::assertSelectorExists('input[name="ingredients[0][quantity]"][value="1.2,3"]');
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_version WHERE title = :title', ['title' => $title]));
        $form['ingredients'][0]['quantity'] = '1,5';
        $client->request('POST', $path, $form);
        self::assertResponseRedirects('/es/editor/recetas', 303);
        self::assertSame('1.500', $connection->fetchOne('SELECT i.quantity FROM recipe_ingredient i JOIN recipe_version v ON v.id = i.version_id WHERE v.title = :title', ['title' => $title]));
    }

    public function testMalformedNestedFormInputIsRejectedRatherThanCoerced(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenEditor());
        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        self::assertNotNull($token);
        $title = 'Ingrediente inválido ' . bin2hex(random_bytes(6));
        $client->request('POST', '/es/editor/recetas/nueva', [
            '_token' => $token,
            'intent' => 'draft',
            'title' => $title,
            'ingredients' => [['reference' => ['unexpected'], 'quantity' => '20', 'unit' => 'g']],
            'steps' => [['instruction' => 'Preparar.']],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
        self::assertSame(0, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM recipe_version WHERE title = :title',
            ['title' => $title],
        ));
    }

    public function testDuplicateRecipeTitlesReceiveDistinctAutomaticSlugs(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenEditor());
        $title = 'Tarta de manzana ' . bin2hex(random_bytes(3));

        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        $form = $crawler->selectButton('Guardar borrador')->form();
        $form['title'] = $title;
        $client->submit($form);
        self::assertResponseRedirects('/es/editor/recetas', 303);

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $first = $connection->fetchAssociative(
            'SELECT r.id, r.slug FROM recipe r INNER JOIN recipe_version v ON v.recipe_id = r.id WHERE v.title = :title ORDER BY r.id ASC LIMIT 1',
            ['title' => $title],
        );
        self::assertNotFalse($first);
        $firstSlug = (string) $first['slug'];

        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        $form = $crawler->selectButton('Guardar borrador')->form();
        $form['title'] = $title;
        $client->submit($form);
        self::assertResponseRedirects('/es/editor/recetas', 303);

        $rows = $connection->fetchAllAssociative(
            'SELECT r.id, r.slug FROM recipe r INNER JOIN recipe_version v ON v.recipe_id = r.id WHERE v.title = :title ORDER BY r.slug ASC',
            ['title' => $title],
        );
        self::assertCount(2, $rows);
        self::assertSame($firstSlug, $rows[0]['slug']);
        self::assertSame(
            $firstSlug . '-' . substr(str_replace('-', '', (string) $rows[1]['id']), -8),
            $rows[1]['slug'],
        );
        self::assertMatchesRegularExpression('/^' . preg_quote($firstSlug, '/') . '-[a-f0-9]{8}$/', (string) $rows[1]['slug']);
    }

    public function testPublisherCannotPublishWithoutIngredientsAndSteps(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenEditor());

        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        $title = 'Receta sin completar ' . bin2hex(random_bytes(4));
        $form = $crawler->selectButton('Publicar receta')->form();
        $form['title'] = $title;
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
        self::assertSame(0, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM recipe_version WHERE title = :title',
            ['title' => $title],
        ));
    }

    public function testDesignatedPublisherCanPublishRecipeAndMeasureEngagement(): void
    {
        $client = static::createClient();
        $user = $this->givenEditor();
        $client->loginUser($user);

        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        self::assertResponseIsSuccessful();

        $title = 'Receta de la comunidad ' . bin2hex(random_bytes(4));
        $form = $crawler->selectButton('Publicar receta')->form();
        $form['title'] = $title;
        $form['ingredients[0][reference]'] = 'patatas';
        $form['steps[0][instruction]'] = 'Cocer las patatas hasta que estén tiernas.';

        $client->submit($form);

        self::assertResponseRedirects('/es/editor/recetas', 303);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $row = $connection->fetchAssociative(
            'SELECT r.id::text AS id, r.slug, v.status FROM recipe r INNER JOIN recipe_version v ON v.recipe_id = r.id WHERE v.title = :title',
            ['title' => $title],
        );

        self::assertNotFalse($row);
        self::assertSame('published', $row['status']);

        $occurredAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $events = [
            ['recipe_impression', ['recipe_id' => $row['id'], 'surface' => 'home', 'locale' => 'es', 'rank' => 1]],
            ['recipe_opened', ['recipe_id' => $row['id'], 'locale' => 'es']],
            ['recipe_shared', ['recipe_id' => $row['id'], 'locale' => 'es']],
            ['cooking_mode_started', ['recipe_id' => $row['id'], 'locale' => 'es']],
            ['cooking_step_completed', ['recipe_id' => $row['id'], 'locale' => 'es', 'step_number' => 1]],
            ['related_recipe_clicked', ['recipe_id' => $row['id'], 'surface' => 'related', 'locale' => 'es', 'rank' => 1]],
            ['author_recipe_clicked', ['recipe_id' => $row['id'], 'surface' => 'author_profile', 'locale' => 'es', 'rank' => 1]],
        ];
        foreach ($events as [$eventName, $properties]) {
            $connection->executeStatement(
                'INSERT INTO product_analytics_event (id, event_name, schema_version, actor_type, user_id, session_hash, properties, occurred_at)
                 VALUES (:id, :event_name, 1, :actor_type, NULL, :session_hash, CAST(:properties AS JSONB), :occurred_at)',
                [
                    'id' => Uuid::v7()->toRfc4122(),
                    'event_name' => $eventName,
                    'actor_type' => 'anonymous',
                    'session_hash' => str_repeat('a', 64),
                    'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
                    'occurred_at' => $occurredAt->format('Y-m-d H:i:s'),
                ],
            );
        }

        // Exercise the real favorite flow; the server records analytics only after the mutation succeeds.
        $favoriteCrawler = $client->request('GET', '/es/recetas/' . $row['id'] . '/favorito?return=%2Fes%2Feditor%2Frecetas');
        self::assertResponseIsSuccessful();
        $client->submit($favoriteCrawler->filter('form')->form());
        self::assertResponseRedirects('/es/editor/recetas', 303);
        self::assertSame(1, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM product_analytics_event WHERE event_name = 'favorite_added' AND properties ->> 'recipe_id' = :recipe_id",
            ['recipe_id' => $row['id']],
        ));

        $client->request('GET', '/es/editor/recetas');
        self::assertResponseIsSuccessful();
        $engagement = $client->getCrawler();
        self::assertSame('1', $engagement->filter('[data-author-engagement-summary] [data-engagement-metric="impressions"] .backoffice__stat-value')->text());
        self::assertSame('1', $engagement->filter('[data-author-engagement-summary] [data-engagement-metric="opens"] .backoffice__stat-value')->text());
        self::assertSame('1', $engagement->filter('[data-author-engagement-summary] [data-engagement-metric="saves"] .backoffice__stat-value')->text());
        self::assertSame('1', $engagement->filter('[data-author-engagement-summary] [data-engagement-metric="shares"] .backoffice__stat-value')->text());
        self::assertSame('1', $engagement->filter('[data-author-engagement-summary] [data-engagement-metric="cooking_starts"] .backoffice__stat-value')->text());
        self::assertSame('1', $engagement->filter('[data-author-engagement-summary] [data-engagement-metric="completed_steps"] .backoffice__stat-value')->text());
        self::assertSame('1', $engagement->filter('[data-author-engagement-summary] [data-engagement-metric="related_clicks"] .backoffice__stat-value')->text());
        self::assertSame('1', $engagement->filter('[data-author-engagement-summary] [data-engagement-metric="author_recipe_clicks"] .backoffice__stat-value')->text());
        self::assertStringContainsString('Actividad (30 d)', (string) $client->getResponse()->getContent());
        self::assertSame('1', $engagement->filter('[data-author-recipe-metrics] [data-author-recipe-metric="opens"] strong')->text());
        self::assertSame('1', $engagement->filter('[data-author-recipe-metrics] [data-author-recipe-metric="saves"] strong')->text());

        $client->request('GET', '/es/recetas/' . $row['slug']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
    }

    public function testPublisherCanTranslateOwnRecipeAndSeesTranslationActions(): void
    {
        $client = static::createClient();
        $user = $this->givenEditor();
        $title = 'Receta propia traducible ' . bin2hex(random_bytes(4));
        $recipeId = $this->givenRecipe($user, $title);
        $translationSlug = 'receita-propia-traducida-' . bin2hex(random_bytes(4));
        $client->loginUser($user);

        $crawler = $client->request('GET', '/es/editor/recetas/' . $recipeId . '/traduccion/gl');
        self::assertResponseIsSuccessful();

        $saveToken = $crawler->filterXPath('//form[contains(@action, "/traduccion/gl") and not(contains(@action, "/publicar"))]//input[@name="_token"]')->attr('value');
        self::assertNotNull($saveToken);
        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/traduccion/gl', [
            '_token' => $saveToken,
            'expected_version' => $crawler->filter('input[name="expected_version"]')->attr('value'),
            'title' => 'Receita propia traducida',
            'slug' => $translationSlug,
            'description' => 'Descrición traducida',
            'ingredients' => [],
            'steps' => [],
        ]);
        self::assertResponseRedirects('/es/editor/recetas/' . $recipeId . '/traduccion/gl', 303);

        $crawler = $client->request('GET', '/es/editor/recetas/' . $recipeId . '/traduccion/gl');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Receita propia traducida', (string) $client->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('#translation-slug'));
        $persistedSlug = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            "SELECT slug FROM recipe_localization WHERE recipe_id = :recipe_id AND locale = 'gl' AND title = :title",
            ['recipe_id' => $recipeId, 'title' => 'Receita propia traducida'],
        );
        self::assertIsString($persistedSlug);
        self::assertNotSame($translationSlug, $persistedSlug);
        self::assertStringStartsWith('receita-propia-traducida', $persistedSlug);

        // The incomplete base recipe fails publication, preserving the visible edit and prior draft.
        $publishForm = $crawler->selectButton('Guardar y publicar traducción')->form();
        $publishForm['title'] = 'Receita editada sen publicar';
        $crawler = $client->submit($publishForm);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Receita editada sen publicar', $crawler->filter('#translation-title')->attr('value'));
        self::assertSame('Receita propia traducida', static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            "SELECT title FROM recipe_localization WHERE recipe_id = :recipe_id AND locale = 'gl' AND is_published = FALSE",
            ['recipe_id' => $recipeId],
        ));

        // The token-only publish action from a pre-upgrade tab must no longer publish anything.
        $session = $client->getSession();
        self::assertNotNull($session);
        $legacyToken = bin2hex(random_bytes(32));
        $session->set('_csrf/editorial_translation_publish_' . $recipeId . '_gl', $legacyToken);
        $session->save();
        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/traduccion/gl/publicar', ['_token' => $legacyToken]);
        self::assertResponseRedirects('/es/editor/recetas/' . $recipeId . '/traduccion/gl', 303);
        $client->followRedirect();
        self::assertStringContainsString('El formulario de publicación ha cambiado.', (string) $client->getResponse()->getContent());

        $client->request('GET', '/es/editor/recetas');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());
        self::assertStringContainsString('/es/editor/recetas/' . $recipeId . '/traduccion/gl', (string) $client->getResponse()->getContent());
    }

    public function testStaleTranslationFormCannotWriteToANewerSourceVersion(): void
    {
        $client = static::createClient();
        $client->loginUser($this->givenEditor());
        $title = 'Versión de origen ' . bin2hex(random_bytes(6));
        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        $source = $crawler->selectButton('Guardar borrador')->form();
        $source['title'] = $title;
        $source['ingredients[0][reference]'] = 'patata';
        $source['steps[0][instruction]'] = 'Cocer.';
        $client->submit($source);
        self::assertResponseRedirects('/es/editor/recetas', 303);
        $recipeId = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT recipe_id FROM recipe_version WHERE title = :title',
            ['title' => $title],
        );
        self::assertIsString($recipeId);

        $translationPath = '/es/editor/recetas/' . $recipeId . '/traduccion/gl';
        $crawler = $client->request('GET', $translationPath);
        $staleForm = $crawler->selectButton('Guardar traducción')->form();
        $staleForm['title'] = 'Receita anterior';
        $staleForm['ingredients[0][reference]'] = 'pataca';
        $staleForm['steps[0][instruction]'] = 'Cocer a pataca.';

        $crawler = $client->request('GET', '/es/editor/recetas/' . $recipeId . '/editar');
        $newSource = $crawler->selectButton('Guardar nueva versión')->form();
        $newSource['ingredients[0][reference]'] = 'arroz';
        $newSource['steps[0][instruction]'] = 'Cocer o arroz.';
        $client->submit($newSource);
        self::assertResponseRedirects('/es/editor/recetas', 303);

        $crawler = $client->submit($staleForm);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('Receita anterior', $crawler->filter('#translation-title')->attr('value'));
        self::assertStringContainsString('Cocer a pataca.', $crawler->filter('textarea[name="steps[0][instruction]"]')->text());
        self::assertSame(0, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM recipe_localization WHERE recipe_id = :id AND locale = 'gl'",
            ['id' => $recipeId],
        ));
    }

    public function testMalformedTranslationFormPreservesValidFieldsWithoutSaving(): void
    {
        $client = static::createClient();
        $user = $this->givenEditor();
        $recipeId = $this->givenRecipe($user, 'Traducción de prueba');
        $client->loginUser($user);
        $path = '/es/editor/recetas/' . $recipeId . '/traduccion/gl';
        $crawler = $client->request('GET', $path);
        $token = $crawler->filterXPath('//form[contains(@action, "/traduccion/gl") and not(contains(@action, "/publicar"))]//input[@name="_token"]')->attr('value');
        self::assertNotNull($token);
        $client->request('POST', $path, ['_token' => $token, 'expected_version' => $crawler->filter('input[name="expected_version"]')->attr('value'), 'title' => ['malformed'], 'description' => 'Descrición conservada']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Descrición conservada', (string) $client->getResponse()->getContent());
        self::assertSame(0, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne("SELECT COUNT(*) FROM recipe_localization WHERE recipe_id = :id AND locale = 'gl'", ['id' => $recipeId]));
    }

    public function testPublisherCannotTranslateAnotherAuthorsRecipe(): void
    {
        $client = static::createClient();
        $owner = $this->givenUser();
        $user = $this->givenEditor();
        $recipeId = $this->givenRecipe($owner, 'Receta ajena no editable');
        $client->loginUser($user);

        $client->request('GET', '/es/editor/recetas/' . $recipeId . '/editar');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/es/editor/recetas/' . $recipeId . '/traduccion/gl');
        self::assertResponseStatusCodeSame(404);
    }

    public function testPublisherDoesNotSeeOrManageLegacyCatalogueRecipesBelongingToAnotherAuthor(): void
    {
        $client = static::createClient();
        $owner = $this->givenUser();
        $editor = $this->givenEditor();
        $title = 'Receta ajena no gestionable ' . bin2hex(random_bytes(4));
        $recipeId = $this->givenRecipe($owner, $title);
        $this->givenRecipe($editor, 'Borrador editorial propio');
        $client->loginUser($editor);
        $crawler = $client->request('GET', '/es/editor/recetas');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($title, (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('/es/editor/recetas/' . $recipeId . '/traduccion/gl', (string) $client->getResponse()->getContent());
        $token = $crawler->filterXPath('//form[contains(@action, "/editor/recetas/") and contains(@action, "/publicar")]//input[@name="_token"]')->first()->attr('value');
        self::assertNotNull($token);
        $client->request('GET', '/es/editor/recetas/' . $recipeId . '/traduccion/gl');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/es/editor/recetas/' . $recipeId . '/editar');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/api/editor/recipes/' . $recipeId . '/publish', server: ['HTTP_X_CSRF_TOKEN' => (string) $token]);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/publicar', ['_token' => (string) $token]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testStaleEditPreservesInputAndRequiresExplicitConfirmation(): void
    {
        $client = static::createClient();
        $editor = $this->givenEditor();
        $recipeId = Uuid::v7()->toRfc4122();
        $slug = 'stale-edit-' . substr(str_replace('-', '', $recipeId), 0, 10);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => $slug,
            'author_id' => $editor->getUserId(),
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'draft',
            'title' => 'Versión inicial',
        ]);

        $client->loginUser($editor);
        $crawler = $client->request('GET', '/es/editor/recetas/' . $recipeId . '/editar');
        self::assertResponseIsSuccessful();
        self::assertSame('1', $crawler->filter('input[name="expected_version"]')->attr('value'));
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        self::assertNotSame('', $token);

        // Simulate another tab saving a new version while this form stays open.
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 2,
            'status' => 'draft',
            'title' => 'Versión guardada en otra pestaña',
        ]);

        $payload = [
            '_token' => $token,
            'expected_version' => '1',
            'title' => 'Mis cambios conservados',
            'slug' => $slug,
            'description' => 'Descripción de mis cambios',
            'prepMinutes' => '10',
            'servings' => '2',
            'ingredients' => [
                ['reference' => 'harina', 'quantity' => '500', 'unit' => 'g'],
            ],
            'steps' => [
                ['instruction' => 'Mezclar los ingredientes.'],
            ],
        ];

        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/editar', $payload);
        self::assertResponseStatusCodeSame(409);
        $response = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Mis cambios conservados', $response);
        self::assertStringContainsString('La receta ha cambiado mientras la editabas.', $response);
        self::assertStringContainsString('Abrir la versión actual en otra pestaña', $response);
        self::assertStringContainsString('name="expected_version" value="2"', $response);
        self::assertSame(2, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM recipe_version WHERE recipe_id = :id',
            ['id' => $recipeId],
        ));

        // Resubmission confirms creating a new version based on the user's preserved input.
        $payload['expected_version'] = '2';
        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/editar', $payload);
        self::assertResponseRedirects('/es/editor/recetas', 303);
        self::assertSame('Mis cambios conservados', $connection->fetchOne(
            'SELECT title FROM recipe_version WHERE recipe_id = :id ORDER BY version_number DESC LIMIT 1',
            ['id' => $recipeId],
        ));
        self::assertSame(3, (int) $connection->fetchOne(
            'SELECT MAX(version_number) FROM recipe_version WHERE recipe_id = :id',
            ['id' => $recipeId],
        ));
    }

    public function testEditingAndPublishingRollsBackNewDraftWhenPublicationConflicts(): void
    {
        $client = static::createClient();
        $editor = $this->givenEditor();
        $recipeId = Uuid::v7()->toRfc4122();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe', ['id' => $recipeId, 'slug' => 'atomic-edit-' . $recipeId, 'author_id' => $editor->getUserId()]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(), 'recipe_id' => $recipeId, 'version_number' => 1,
            'status' => 'draft', 'title' => 'Original draft',
        ]);
        $client->loginUser($editor);
        $crawler = $client->request('GET', '/es/editor/recetas/' . $recipeId . '/editar');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        self::assertNotNull($token);
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION test_conflict_editorial_publication() RETURNS trigger LANGUAGE plpgsql
            AS $$ BEGIN RAISE EXCEPTION 'synthetic publication conflict' USING ERRCODE = '23505'; END; $$
            SQL);
        $connection->executeStatement(sprintf(
            "CREATE TRIGGER test_conflict_editorial_publication BEFORE UPDATE OF is_published ON recipe_localization FOR EACH ROW WHEN (NEW.recipe_id = '%s'::uuid AND NEW.is_published) EXECUTE FUNCTION test_conflict_editorial_publication()",
            $recipeId,
        ));
        try {
            $client->request('POST', '/es/editor/recetas/' . $recipeId . '/editar', [
                '_token' => $token, 'expected_version' => '1', 'intent' => 'publish',
                'title' => 'Keep these changes', 'ingredients' => [['reference' => 'harina', 'unit' => 'g']],
                'steps' => [['instruction' => 'Preparar.']],
            ]);
            self::assertResponseStatusCodeSame(409);
            self::assertStringContainsString('Keep these changes', (string) $client->getResponse()->getContent());
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM recipe_version WHERE recipe_id = :id', ['id' => $recipeId]));
            self::assertSame('Original draft', $connection->fetchOne('SELECT title FROM recipe_version WHERE recipe_id = :id', ['id' => $recipeId]));
        } finally {
            $connection->executeStatement('DROP TRIGGER test_conflict_editorial_publication ON recipe_localization');
            $connection->executeStatement('DROP FUNCTION test_conflict_editorial_publication()');
        }
    }

    public function testPublisherCannotPublishAnotherAuthorsRecipe(): void
    {
        $client = static::createClient();
        $attacker = $this->givenEditor();
        $owner = $this->givenUser();
        $recipeId = $this->givenRecipe($owner, 'Receta de otro autor');
        $this->givenRecipe($attacker, 'Borrador del atacante');
        $client->loginUser($attacker);

        $crawler = $client->request('GET', '/es/editor/recetas');
        $token = $crawler->filterXPath('//form[contains(@action, "/editor/recetas/") and contains(@action, "/publicar")]//input[@name="_token"]')->first()->attr('value');
        self::assertNotNull($token);

        $client->request('POST', '/api/editor/recipes/' . $recipeId . '/publish');
        self::assertResponseStatusCodeSame(403);

        $client->request(
            'POST',
            '/api/editor/recipes/' . $recipeId . '/publish',
            [],
            [],
            ['HTTP_X_CSRF_TOKEN' => (string) $token],
        );
        self::assertResponseStatusCodeSame(404);

        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/publicar', ['_token' => $token]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('draft', static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT status FROM recipe_version WHERE recipe_id = :id',
            ['id' => $recipeId],
        ));
    }

    public function testAuthorCanSoftDeleteOwnRecipeAndDeletedRecipeIsNotPublic(): void
    {
        $client = static::createClient();
        $user = $this->givenEditor();
        $client->loginUser($user);

        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        $title = 'Receta publicada para retirar ' . bin2hex(random_bytes(4));
        $form = $crawler->selectButton('Publicar receta')->form();
        $form['title'] = $title;
        $form['ingredients[0][reference]'] = 'patatas';
        $form['steps[0][instruction]'] = 'Cocer las patatas hasta que estén tiernas.';
        $client->submit($form);

        self::assertResponseRedirects('/es/editor/recetas', 303);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $recipe = $connection->fetchAssociative(
            'SELECT r.id, v.status FROM recipe r INNER JOIN recipe_version v ON v.recipe_id = r.id WHERE v.title = :title',
            ['title' => $title],
        );
        self::assertNotFalse($recipe);
        $recipeId = (string) $recipe['id'];
        self::assertSame('published', $recipe['status']);

        $slug = $connection->fetchOne(
            "SELECT slug FROM recipe_localized_slug WHERE recipe_id = :id AND locale = 'es' AND is_current = TRUE",
            ['id' => $recipeId],
        );
        self::assertIsString($slug);
        $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/es/editor/recetas');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($title, (string) $client->getResponse()->getContent());

        $token = $crawler->filterXPath('//form[contains(@action, "/editor/recetas/' . $recipeId . '/eliminar")]//input[@name="_token"]')->attr('value');
        self::assertNotNull($token);
        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/eliminar', ['_token' => $token]);

        self::assertResponseRedirects('/es/editor/recetas', 303);
        $client->request('GET', '/es/editor/recetas');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($title, (string) $client->getResponse()->getContent());
        self::assertFalse($connection->fetchOne(
            'SELECT id FROM recipe WHERE id = :id AND deleted_at IS NULL',
            ['id' => $recipeId],
        ));
        self::assertNotFalse($connection->fetchOne(
            'SELECT deleted_at FROM recipe WHERE id = :id AND deleted_at IS NOT NULL',
            ['id' => $recipeId],
        ));
        self::assertSame(1, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM recipe_version WHERE recipe_id = :id',
            ['id' => $recipeId],
        ));

        $client->request('GET', '/es/recetas/' . $slug);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAuthorCannotSoftDeleteAnotherAuthorsRecipe(): void
    {
        $client = static::createClient();
        $owner = $this->givenUser();
        $user = $this->givenEditor();
        $recipeId = $this->givenRecipe($owner, 'Receta de otro autor');
        $client->loginUser($user);

        $session = $client->getSession();
        self::assertNotNull($session);
        $token = bin2hex(random_bytes(32));
        $session->set('_csrf/editorial_recipe_delete_' . $recipeId, $token);
        $session->save();

        $client->request('POST', '/es/editor/recetas/' . $recipeId . '/eliminar', ['_token' => $token]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($recipeId, static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT id FROM recipe WHERE id = :id AND deleted_at IS NULL',
            ['id' => $recipeId],
        ));
    }

    public function testAnonymousUserCannotAccessEditorialArea(): void
    {
        $client = static::createClient();

        $client->request('GET', '/es/editor/recetas');

        self::assertResponseRedirects('/es/acceder');
    }


    #[DataProvider('publicLinkStates')]
    public function testEditorialPublicLinkReflectsActualPublication(string $state, string $locale): void
    {
        $client = static::createClient();
        $editor = $this->givenEditor();
        $client->loginUser($editor);
        $marker = bin2hex(random_bytes(5));
        $title = 'Publicación ' . $marker;
        $crawler = $client->request('GET', '/es/editor/recetas/nueva');
        $create = $crawler->selectButton('draft' === $state ? 'Guardar borrador' : 'Publicar receta')->form();
        $create['title'] = $title;
        $create['ingredients[0][reference]'] = 'patata';
        $create['steps[0][instruction]'] = 'Cocer.';
        $client->submit($create);
        self::assertResponseRedirects('/es/editor/recetas', 303);
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $row = $connection->fetchAssociative('SELECT r.id, r.slug FROM recipe r JOIN recipe_version v ON v.recipe_id = r.id WHERE v.title = :title', ['title' => $title]);
        self::assertNotFalse($row);
        $recipeId = $row['id'];
        $spanishSlug = $row['slug'];
        $publicTitle = $title;

        if ('new_draft' === $state) {
            $crawler = $client->request('GET', '/es/editor/recetas/' . $recipeId . '/editar');
            $edit = $crawler->selectButton('Guardar nueva versión')->form();
            $edit['title'] = 'Borrador ' . $marker;
            $client->submit($edit);
            self::assertResponseRedirects('/es/editor/recetas', 303);
            self::assertSame('draft', $connection->fetchOne('SELECT status FROM recipe_version WHERE recipe_id = :id ORDER BY version_number DESC LIMIT 1', ['id' => $recipeId]));
            $client->request('GET', '/es/recetas/' . $spanishSlug);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $title);
        }
        if ('hidden' === $state) {
            $connection->executeStatement("INSERT INTO content_moderation (target_type, target_id, visibility, updated_at) VALUES ('recipe', :id, 'hidden', CURRENT_TIMESTAMP)", ['id' => $recipeId]);
            $client->request('GET', '/es/recetas/' . $spanishSlug);
            self::assertResponseStatusCodeSame(404);
        }
        if (in_array($state, ['gl_only', 'both_locales'], true)) {
            $crawler = $client->request('GET', '/es/editor/recetas/' . $recipeId . '/traduccion/gl');
            $translation = $crawler->selectButton('Guardar y publicar traducción')->form();
            $translationTitle = 'Receita pública ' . $marker;
            $translation['title'] = $translationTitle;
            $publicTitle = 'gl' === $locale || 'gl_only' === $state ? $translationTitle : $title;
            $translation['ingredients[0][reference]'] = 'pataca';
            $translation['steps[0][instruction]'] = 'Cocer a pataca.';
            $client->submit($translation);
            self::assertResponseRedirects('/es/editor/recetas/' . $recipeId . '/traduccion/gl', 303);
            if ('gl_only' === $state) {
                $connection->executeStatement("UPDATE recipe_localized_slug SET is_public = FALSE WHERE recipe_id = :id AND locale = 'es'", ['id' => $recipeId]);
            }
        }

        $path = 'es' === $locale ? '/es/editor/recetas' : '/gl/editor/receitas';
        $crawler = $client->request('GET', $path . '?q=' . $marker);
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('.backoffice__table tbody tr');
        self::assertCount(1, $row);
        $publicLink = $row->selectLink('es' === $locale ? 'Ver pública' : 'Ver publicación');
        if (in_array($state, ['hidden', 'draft'], true)) {
            self::assertCount(0, $publicLink);
            return;
        }
        self::assertCount(1, $publicLink);
        $client->click($publicLink->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', $publicTitle);
        self::assertSame($locale, $client->getCrawler()->filter('html')->attr('lang'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function publicLinkStates(): iterable
    {
        yield 'draft after publication in Spanish' => ['new_draft', 'es'];
        yield 'draft after publication in Galician' => ['new_draft', 'gl'];
        yield 'globally hidden in Spanish' => ['hidden', 'es'];
        yield 'globally hidden in Galician' => ['hidden', 'gl'];
        yield 'only Galician is publicly accessible' => ['gl_only', 'es'];
        yield 'prefer Galician on a Galician list' => ['both_locales', 'gl'];
        yield 'prefer Spanish on a Spanish list' => ['both_locales', 'es'];
        yield 'unpublished draft' => ['draft', 'es'];
    }

    private function givenRecipe(UserRecord $owner, string $title): string
    {
        $recipeId = Uuid::v7()->toRfc4122();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'permission-test-' . substr(str_replace('-', '', $recipeId), 0, 12),
            'author_id' => $owner->getUserId(),
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'draft',
            'title' => $title,
        ]);

        return $recipeId;
    }

    private function givenEditor(): UserRecord
    {
        $publisher = $this->givenUser(['ROLE_EDITOR']);
        $this->designatePublisher($publisher);

        return $publisher;
    }

    /** @param list<string> $roles */
    private function givenUser(array $roles = []): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'recipe-contributor-' . bin2hex(random_bytes(4)) . '@example.test',
            'placeholder',
            $roles,
        );
        $user->changePublicDisplayName('Autora de prueba');
        $user->changePasswordHash(password_hash('correct-password', PASSWORD_BCRYPT));

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
