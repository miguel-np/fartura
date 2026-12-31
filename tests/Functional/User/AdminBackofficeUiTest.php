<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Review\Application\ModerationService;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

final class AdminBackofficeUiTest extends FunctionalWebTestCase
{
    public function testAdminDashboardUsesOperationalBackoffice(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('admin-backoffice-' . bin2hex(random_bytes(4)) . '@example.test', ['ROLE_ADMIN']);
        $this->loginVerifiedAdmin($client, $admin);

        $crawler = $client->request('GET', '/es/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Panel de administración');
        self::assertSelectorExists('.backoffice__stats');
        $statValues = $crawler->filter('.backoffice__stat-value');
        self::assertCount(2, $statValues);
        $connection = static::getContainer()->get(Connection::class);
        self::assertSame((string) $connection->fetchOne("SELECT COUNT(*) FROM recipe_review WHERE status = 'pending'"), $statValues->eq(0)->text());
        self::assertSame((string) $connection->fetchOne("SELECT COUNT(*) FROM content_report WHERE status IN ('reported', 'reviewing')"), $statValues->eq(1)->text());
        self::assertSelectorTextContains('.backoffice__stats a[href="/es/admin/opiniones"]', 'Abrir cola de opiniones');
        self::assertSelectorTextContains('.backoffice__stats a[href="/es/admin/denuncias"]', 'Abrir cola de denuncias');
        self::assertSelectorNotExists('a[href="/es/editor/recetas"]');
    }

    public function testAdminCanFilterModerationQueues(): void
    {
        $client = static::createClient();
        $admin = $this->createUser('admin-filter-' . bin2hex(random_bytes(4)) . '@example.test', ['ROLE_ADMIN']);
        $reviewer = $this->createUser('reviewer-' . bin2hex(random_bytes(4)) . '@example.test');
        $connection = static::getContainer()->get(Connection::class);

        $recipeId = Uuid::v7()->toRfc4122();
        $connection->insert('recipe', [
            'id' => $recipeId,
            'slug' => 'queue-filter-' . bin2hex(random_bytes(3)),
            'author_id' => $reviewer->getUserId(),
        ]);
        $connection->insert('recipe_version', [
            'id' => Uuid::v7()->toRfc4122(),
            'recipe_id' => $recipeId,
            'version_number' => 1,
            'status' => 'published',
            'title' => 'Tarta de filtro',
        ]);
        $connection->insert('recipe_review', [
            'id' => Uuid::v7()->toRfc4122(),
            'user_id' => $reviewer->getUserId(),
            'recipe_id' => $recipeId,
            'rating' => 2,
            'body' => 'Caso pendiente de revisión.',
            'status' => 'pending',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        $this->loginVerifiedAdmin($client, $admin);
        $crawler = $client->request('GET', '/es/admin/opiniones?q=filtro&rating=2');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.backoffice__table', 'Tarta de filtro');
        self::assertSelectorTextContains('.backoffice__result-count', '1');

        $crawler = $client->request('GET', '/es/admin/opiniones?q=no-existe');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.backoffice__empty', 'No hay opiniones que coincidan.');

        $reportId = Uuid::v7()->toRfc4122();
        $targetId = Uuid::v7()->toRfc4122();
        $connection->insert('content_report', [
            'id' => $reportId,
            'reporter_id' => $reviewer->getUserId(),
            'target_type' => 'review',
            'target_id' => $targetId,
            'reason' => 'spam',
            'status' => 'reported',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'resolved_by' => null,
            'resolution_note' => null,
            'resolved_at' => null,
        ]);

        $crawler = $client->request('GET', '/es/admin/denuncias?status=reported&q=' . $targetId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.backoffice__table', 'Spam');
        self::assertSelectorTextContains('.backoffice__result-count', '1');
    }

    #[DataProvider('moderationSurfaces')]
    public function testModerationCountsAndFiltersAreNotLimitedToTheFirstHundred(string $surface): void
    {
        $client = static::createClient();
        $marker = 'queue-volume-' . bin2hex(random_bytes(5));
        $admin = $this->createUser($marker . '-admin@example.test', ['ROLE_ADMIN']);
        $reviewer = $this->createUser($marker . '-reporter@example.test');
        $connection = static::getContainer()->get(Connection::class);
        $pendingBefore = (int) $connection->fetchOne("SELECT COUNT(*) FROM recipe_review WHERE status = 'pending'");
        $openBefore = (int) $connection->fetchOne("SELECT COUNT(*) FROM content_report WHERE status IN ('reported', 'reviewing')");
        $lastRecipe = '';
        try {
            for ($i = 0; $i <= 100; ++$i) {
                $recipe = Uuid::v7()->toRfc4122();
                $lastRecipe = $recipe;
                $title = $i === 100 ? $marker . '-last' : $marker . '-older';
                $created = $i === 100 ? '2026-01-01 00:00:00' : '2020-01-01 00:00:00';
                $connection->insert('recipe', ['id' => $recipe, 'slug' => $marker . '-' . $i, 'author_id' => $reviewer->id()]);
                $connection->insert('recipe_version', ['id' => Uuid::v7()->toRfc4122(), 'recipe_id' => $recipe, 'version_number' => 1, 'status' => 'published', 'title' => $title]);
                $connection->insert('recipe_review', ['id' => Uuid::v7()->toRfc4122(), 'user_id' => $reviewer->id(), 'recipe_id' => $recipe, 'rating' => 5, 'body' => $title, 'status' => 'pending', 'created_at' => $created]);
                $connection->insert('content_report', ['id' => Uuid::v7()->toRfc4122(), 'reporter_id' => $reviewer->id(), 'target_type' => 'recipe', 'target_id' => $recipe, 'reason' => 'spam', 'status' => 'reported', 'created_at' => $created]);
            }
            $this->loginVerifiedAdmin($client, $admin);
            if ('dashboard' === $surface) {
                $crawler = $client->request('GET', '/es/admin');
                self::assertResponseIsSuccessful();
                $stats = $crawler->filter('.backoffice__stat-value');
                self::assertSame((string) ($pendingBefore + 101), $stats->eq(0)->text());
                self::assertSame((string) ($openBefore + 101), $stats->eq(1)->text());
            } elseif ('reviews' === $surface) {
                $client->request('GET', '/es/admin/opiniones?q=' . $marker . '-last&rating=5');
                self::assertResponseIsSuccessful();
                self::assertSelectorTextContains('.backoffice__table', $marker . '-last');
            } else {
                $client->request('GET', '/es/admin/denuncias?status=reported&q=' . $lastRecipe);
                self::assertResponseIsSuccessful();
                self::assertSelectorTextContains('.backoffice__table', $lastRecipe);
            }
        } finally {
            $connection->delete('content_report', ['reporter_id' => $reviewer->id()]);
            $connection->delete('recipe', ['author_id' => $reviewer->id()]);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function moderationSurfaces(): iterable
    {
        foreach (['dashboard', 'reviews', 'reports'] as $surface) {
            yield $surface => [$surface];
        }
    }


    public function testGalicianModerationQueueLinksToTheReviewedRecipeWhenSlugsCollide(): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        $admin = $this->createUser('queue-admin-' . $token . '@example.test', ['ROLE_ADMIN']);
        $user = $this->createUser('queue-author-' . $token . '@example.test');
        $target = $this->recipe($user, 'moderation-target-' . $token, 'Receta revisada ' . $token);
        $other = $this->recipe($user, 'moderation-other-' . $token, 'Otra receta ' . $token);
        $this->translate($other, $target->slug(), 'Receita competidora ' . $token);
        $this->pendingReview($user, $target, $token);

        $this->loginVerifiedAdmin($client, $admin);
        $crawler = $client->request('GET', '/gl/admin/opinions?q=' . $token);
        self::assertResponseIsSuccessful();
        $client->click($crawler->selectLink('Receta revisada ' . $token)->link());
        self::assertResponseIsSuccessful();
        self::assertSame('Receta revisada ' . $token, $client->getCrawler()->filter('h1')->text());
        self::assertSame('gl', $client->getCrawler()->filter('html')->attr('lang'));
    }

    #[DataProvider('unavailableRecipes')]
    public function testModerationQueueRetainsPendingReviewButDoesNotLinkToUnavailableRecipe(string $state, string $locale): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        $admin = $this->createUser('queue-admin-' . $token . '@example.test', ['ROLE_ADMIN']);
        $user = $this->createUser('queue-author-' . $token . '@example.test');
        $target = $this->recipe($user, 'moderation-target-' . $token, 'Receta revisada ' . $token, 'draft' !== $state);
        $this->pendingReview($user, $target, $token);
        $connection = static::getContainer()->get(Connection::class);
        if ('hidden' === $state) {
            $connection->executeStatement(
                "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at) VALUES ('recipe', :id, 'hidden', CURRENT_TIMESTAMP)",
                ['id' => $target->id()->value()],
            );
        } elseif ('withdrawn' === $state) {
            static::getContainer()->get(RecipeRepository::class)->softDelete($target->id(), $user->id());
        }

        $this->loginVerifiedAdmin($client, $admin);
        $path = 'gl' === $locale ? '/gl/admin/opinions' : '/es/admin/opiniones';
        $crawler = $client->request('GET', $path . '?q=' . $token . '&rating=2');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('.backoffice__table tbody tr');
        self::assertCount(1, $row);
        self::assertStringContainsString('Pendiente ' . $token, $row->text());
        self::assertStringContainsString('draft' === $state ? $target->slug()->value() : 'Receta revisada ' . $token, $row->text());
        self::assertCount(2, $row->filter('form'));
        self::assertCount(0, $row->filter('a[href*="/recetas/"], a[href*="/receitas/"]'));
        self::assertStringContainsString('gl' === $locale ? 'Non dispoñible publicamente' : 'No disponible públicamente', $row->text());
    }

    /** @return iterable<string, array{string, string}> */
    public static function unavailableRecipes(): iterable
    {
        foreach (['hidden', 'withdrawn', 'draft'] as $state) {
            foreach (['es', 'gl'] as $locale) {
                yield $state . '-' . $locale => [$state, $locale];
            }
        }
    }

    public function testModerationQueueUsesTheRemainingPublicGalicianLocalization(): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        $admin = $this->createUser('queue-admin-' . $token . '@example.test', ['ROLE_ADMIN']);
        $user = $this->createUser('queue-author-' . $token . '@example.test');
        $target = $this->recipe($user, 'moderation-target-' . $token, 'Receta revisada ' . $token);
        $other = $this->recipe($user, 'moderation-other-' . $token, 'Receta competidora ' . $token);
        $this->translate($target, $other->slug(), 'Receita revisada ' . $token);
        $this->pendingReview($user, $target, $token);
        static::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE recipe_localized_slug SET is_public = FALSE WHERE recipe_id = :id AND locale = 'es'",
            ['id' => $target->id()->value()],
        );

        $this->loginVerifiedAdmin($client, $admin);
        $crawler = $client->request('GET', '/es/admin/opiniones?q=' . $token);
        self::assertResponseIsSuccessful();
        $link = $crawler->filter('.backoffice__table tbody tr td')->first()->filter('a');
        self::assertCount(1, $link);
        $client->click($link->link());
        self::assertResponseIsSuccessful();
        self::assertSame('Receita revisada ' . $token, $client->getCrawler()->filter('h1')->text());
        self::assertSame('es', $client->getCrawler()->filter('html')->attr('lang'));
        $crawler = $client->request('GET', '/es/admin/opiniones?q=' . rawurlencode('Receita revisada ' . $token));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectLink('Receita revisada ' . $token));
    }


    #[DataProvider('staleReviewDecisions')]
    public function testStaleLegacyQueueDecisionCannotOverrideAnEarlierDecision(string $first, string $locale): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        $admin = $this->createUser('queue-admin-' . $token . '@example.test', ['ROLE_ADMIN']);
        $user = $this->createUser('queue-author-' . $token . '@example.test');
        $target = $this->recipe($user, 'moderation-stale-' . $token, 'Receta revisada ' . $token);
        $this->pendingReview($user, $target, $token);
        $this->loginVerifiedAdmin($client, $admin);
        $path = 'gl' === $locale ? '/gl/admin/opinions' : '/es/admin/opiniones';
        $query = $path . '?q=' . $token . '&rating=2';
        $crawler = $client->request('GET', $query);
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('.backoffice__table tbody tr');
        self::assertCount(1, $row);
        $opposite = 'approved' === $first ? 'rejected' : 'approved';
        $firstForm = $row->selectButton('approved' === $first ? 'Aprobar' : ('gl' === $locale ? 'Rexeitar' : 'Rechazar'))->form();
        $staleForm = $row->selectButton('approved' === $opposite ? 'Aprobar' : ('gl' === $locale ? 'Rexeitar' : 'Rechazar'))->form();
        $client->submit($firstForm);
        self::assertResponseRedirects($query, 303);
        self::assertSame($first, static::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM recipe_review WHERE recipe_id = :id', ['id' => $target->id()->value()]));
        $client->followRedirect();
        self::assertSelectorExists('.flash-success');

        // Another tab still holds the original form with a valid CSRF token.
        $client->submit($staleForm);
        self::assertResponseRedirects($query, 303);
        self::assertSame($first, static::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM recipe_review WHERE recipe_id = :id', ['id' => $target->id()->value()]));
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'gl' === $locale ? 'Esta opinión xa non está pendente' : 'Esta opinión ya no está pendiente');
        self::assertSelectorNotExists('.flash-success');
    }

    /** @return iterable<string, array{string, string}> */
    public static function staleReviewDecisions(): iterable
    {
        yield 'reject then approve' => ['rejected', 'es'];
        yield 'approve then reject' => ['approved', 'gl'];
    }

    public function testLegacyQueueReportsAnOpinionThatWasRemovedBeforeSubmission(): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        $admin = $this->createUser('queue-admin-' . $token . '@example.test', ['ROLE_ADMIN']);
        $user = $this->createUser('queue-author-' . $token . '@example.test');
        $target = $this->recipe($user, 'moderation-stale-' . $token, 'Receta revisada ' . $token);
        $this->pendingReview($user, $target, $token);
        $this->loginVerifiedAdmin($client, $admin);
        $query = '/es/admin/opiniones?q=' . $token . '&rating=2';
        $crawler = $client->request('GET', $query);
        self::assertResponseIsSuccessful();
        $staleForm = $crawler->selectButton('Aprobar')->form();
        static::getContainer()->get(Connection::class)->delete('recipe_review', ['recipe_id' => $target->id()->value()]);
        $client->submit($staleForm);
        self::assertResponseRedirects($query, 303);
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Esta opinión ya no está pendiente');
        self::assertSelectorNotExists('.flash-success');
        self::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM recipe_review WHERE recipe_id = :id', ['id' => $target->id()->value()]));
    }


    public function testExplicitAdminModerationApiStillAcceptsAnExistingDecisionWithCsrf(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $token = bin2hex(random_bytes(5));
        $admin = $this->createUser('queue-api-admin-' . $token . '@example.test', ['ROLE_ADMIN']);
        $user = $this->createUser('queue-api-author-' . $token . '@example.test');
        $target = $this->recipe($user, 'moderation-api-' . $token, 'Receta revisada ' . $token);
        $this->pendingReview($user, $target, $token);
        $connection = static::getContainer()->get(Connection::class);
        $reviewId = $connection->fetchOne('SELECT id FROM recipe_review WHERE recipe_id = :id', ['id' => $target->id()->value()]);
        self::assertIsString($reviewId);
        $connection->update('recipe_review', ['status' => 'rejected'], ['id' => $reviewId]);

        $this->loginVerifiedAdmin($client, $admin);
        $client->request('GET', '/');
        self::assertResponseRedirects('/es');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $csrf = bin2hex(random_bytes(32));
        $client->getRequest()->getSession()->set('_csrf/community_review_moderate', $csrf);
        $client->getRequest()->getSession()->save();
        $url = '/api/admin/reviews/' . $reviewId;
        $payload = json_encode(['status' => 'approved'], JSON_THROW_ON_ERROR);
        $client->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf], content: $payload);
        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'approved'], json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('approved', $connection->fetchOne('SELECT status FROM recipe_review WHERE id = :id', ['id' => $reviewId]));
    }


    #[DataProvider('reportFeedbackLocales')]
    public function testRejectedReportDoesNotClaimContentIsVisibleWhenAnotherReportHidesIt(string $locale): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        $admin = $this->createUser('report-admin-' . $token . '@example.test', ['ROLE_ADMIN']);
        $reporter = $this->createUser('report-first-' . $token . '@example.test');
        $other = $this->createUser('report-second-' . $token . '@example.test');
        $recipe = $this->recipe($reporter, 'report-feedback-' . $token, 'Receta denunciada ' . $token);
        $moderation = static::getContainer()->get(ModerationService::class);
        $firstId = $moderation->createReport($reporter->id(), 'recipe', $recipe->id()->value(), 'spam')['id'];
        $secondId = $moderation->createReport($other->id(), 'recipe', $recipe->id()->value(), 'other')['id'];
        $moderation->resolveReport($admin->id(), $secondId, 'resolved');
        $moderation->resolveReport($admin->id(), $firstId, 'rejected');
        $this->loginVerifiedAdmin($client, $admin);
        $query = '/' . $locale . '/admin/denuncias?q=' . $reporter->getUserIdentifier() . '&status=rejected';
        $client->request('GET', $query);
        self::assertResponseIsSuccessful();
        $connection = static::getContainer()->get(Connection::class);
        self::assertSame('hidden', $connection->fetchOne("SELECT visibility FROM content_moderation WHERE target_type = 'recipe' AND target_id = :target", ['target' => $recipe->id()->value()]));
        self::assertSelectorTextContains('.backoffice__table tbody tr', 'gl' === $locale ? 'Rexeitada' : 'Rechazada');
        self::assertSelectorTextContains('.backoffice__table tbody tr', 'Oculto por moderación');
        self::assertStringNotContainsString('gl' === $locale ? 'contido visible' : 'contenido visible', $client->getCrawler()->filter('.backoffice__table tbody tr')->text());
        static::getContainer()->get(ModerationService::class)->resolveReport($admin->id(), $secondId, 'rejected');
        $client->request('GET', $query);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.backoffice__table tbody tr', 'gl' === $locale ? 'Sen ocultación por moderación' : 'Sin ocultación por moderación');

    }

    #[DataProvider('reportDecisions')]
    public function testReportDecisionShowsLocalizedFeedbackWithFilters(string $locale, string $decision): void
    {
        $client = static::createClient();
        $token = bin2hex(random_bytes(5));
        $admin = $this->createUser('report-admin-' . $token . '@example.test', ['ROLE_ADMIN']);
        $reporter = $this->createUser('report-first-' . $token . '@example.test');
        $recipe = $this->recipe($reporter, 'report-feedback-' . $token, 'Receta denunciada ' . $token);
        $moderation = static::getContainer()->get(ModerationService::class);
        $reportId = $moderation->createReport($reporter->id(), 'recipe', $recipe->id()->value(), 'spam')['id'];
        $this->loginVerifiedAdmin($client, $admin);
        $query = '/' . $locale . '/admin/denuncias?q=' . $reporter->getUserIdentifier() . '&status=reported';
        $crawler = $client->request('GET', $query);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('.backoffice__table tbody tr form')->first()->form();
        $client->submit($form, ['status' => $decision]);
        self::assertResponseRedirects($query, 303);
        $client->followRedirect();
        if ('invalid' === $decision) {
            self::assertSelectorTextContains('.flash-error[role="alert"]', 'gl' === $locale ? 'Non puidemos actualizar a denuncia' : 'No hemos podido actualizar la denuncia');
            self::assertSelectorNotExists('.flash-success');
        } else {
            self::assertSelectorTextContains('.flash-success[role="status"]', 'Denuncia actualizada');
            self::assertSelectorNotExists('.flash-error');
        }
        self::assertSame('invalid' === $decision ? 'reported' : $decision, static::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM content_report WHERE id = :id', ['id' => $reportId]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportDecisions(): iterable
    {
        foreach (['es', 'gl'] as $locale) {
            foreach (['reviewing', 'invalid', 'resolved', 'rejected'] as $decision) {
                yield $locale . '-' . $decision => [$locale, $decision];
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportFeedbackLocales(): iterable
    {
        yield 'spanish' => ['es'];
        yield 'galician' => ['gl'];
    }

    private function recipe(UserRecord $user, string $slug, string $title, bool $publish = true): Recipe
    {
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $version = RecipeVersion::draft(1, $title);
        $version->addIngredient(new RecipeIngredient('patata', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar.'));
        $recipe = Recipe::create(RecipeId::fromString(Uuid::v7()->toRfc4122()), Slug::fromString($slug), $user->id(), $version);
        $recipes->save($recipe);
        if ($publish) {
            $recipe->publishVersion(1);
            $recipes->publish($recipe, 1, 'es');
        }

        return $recipe;
    }

    private function translate(Recipe $recipe, Slug $slug, string $title): void
    {
        static::getContainer()->get(RecipeRepository::class)->saveTranslation($recipe, new RecipeLocalization(
            $recipe->id(),
            1,
            'gl',
            $slug,
            $title,
            'Receita de proba.',
            [['position' => 1, 'reference' => 'patata', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Preparar.']],
        ), true);
    }

    private function pendingReview(UserRecord $user, Recipe $recipe, string $token): void
    {
        static::getContainer()->get(Connection::class)->insert('recipe_review', [
            'id' => Uuid::v7()->toRfc4122(),
            'user_id' => $user->id(),
            'recipe_id' => $recipe->id()->value(),
            'rating' => 2,
            'body' => 'Pendiente ' . $token,
            'status' => 'pending',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }

    private function createUser(string $email, array $roles = []): UserRecord
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            $email,
            'placeholder',
            $roles,
        );
        $user->changePublicDisplayName('Admin test');
        $user->changePasswordHash(password_hash('correct-password', PASSWORD_BCRYPT));
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
