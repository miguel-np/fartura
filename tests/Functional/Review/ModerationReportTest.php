<?php

declare(strict_types=1);

namespace App\Tests\Functional\Review;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Review\Application\CommunityService;
use App\Review\Application\ModerationService;
use App\Shared\Security\PublicContentVisibility;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class ModerationReportTest extends FunctionalWebTestCase
{
    public function testAnonymousCannotCreateReport(): void
    {
        $client = static::createClient();
        $client->request(
            'POST',
            '/api/community/reports',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => 'invalid',
            ],
            content: json_encode([
                'targetType' => 'recipe',
                'targetId' => Uuid::v7()->toRfc4122(),
                'reason' => 'spam',
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('content-type', 'application/json');
    }

    public function testUserCanReportOnlyOncePerTarget(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('reporter-' . bin2hex(random_bytes(5)) . '@example.test');
        $client->loginUser($user);
        $client->request('GET', '/');

        $token = $this->csrfToken($client, 'community_report');
        $targetId = Uuid::v7()->toRfc4122();

        $request = static function () use ($client, $token, $targetId): void {
            $client->request(
                'POST',
                '/api/community/reports',
                server: [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_X_CSRF_TOKEN' => $token,
                ],
                content: json_encode([
                    'targetType' => 'recipe',
                    'targetId' => $targetId,
                    'reason' => 'spam',
                ], JSON_THROW_ON_ERROR),
            );
        };

        $request();
        self::assertResponseStatusCodeSame(201);
        $first = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($first['id']);

        $request();
        self::assertResponseStatusCodeSame(200);
        $second = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($second['duplicate']);
    }

    public function testAdminStateTransitionsAndGlobalVisibility(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $reporter = $this->createUser('reporter-state-' . bin2hex(random_bytes(5)) . '@example.test');
        $admin = $this->createUser('admin-state-' . bin2hex(random_bytes(5)) . '@example.test', ['ROLE_ADMIN']);
        $recipeId = Uuid::v7()->toRfc4122();
        $reviewId = Uuid::v7()->toRfc4122();

        $connection = static::getContainer()->get(Connection::class);
        $version = RecipeVersion::draft(1, 'Receta para moderación');
        $version->addIngredient(new RecipeIngredient('ingrediente', '1', 'ud', null, 1, false));
        $version->addStep(new RecipeStep(1, 'Preparar y servir.'));
        $recipe = Recipe::create(RecipeId::fromString($recipeId), Slug::fromString('moderation-test-' . bin2hex(random_bytes(4))), $reporter->id(), $version);
        $recipes = static::getContainer()->get(RecipeRepository::class);
        $recipes->save($recipe);
        $recipe->publishVersion(1);
        $recipes->publish($recipe, 1, 'es');
        $connection->insert('recipe_review', [
            'id' => $reviewId,
            'user_id' => $reporter->id(),
            'recipe_id' => $recipeId,
            'rating' => 5,
            'body' => 'Visible before global moderation.',
            'status' => 'approved',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        $community = static::getContainer()->get(CommunityService::class);
        $moderation = static::getContainer()->get(ModerationService::class);
        $visibility = static::getContainer()->get(PublicContentVisibility::class);
        $reportResult = $moderation->createReport($reporter->id(), 'review', $reviewId, 'spam');
        $reportId = $reportResult['id'];
        self::assertTrue($visibility->isVisible('review', $reviewId));
        self::assertCount(1, $community->approvedReviewsForRecipe($recipeId));

        $client->loginUser($reporter);
        $client->request('GET', '/');
        $token = $this->csrfToken($client, 'community_report_resolve');
        $client->request(
            'POST',
            '/api/admin/reports/' . $reportId,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $token,
            ],
            content: json_encode(['status' => 'resolved'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(403);

        $this->loginVerifiedAdmin($client, $admin);
        $queue = $client->request('GET', '/es/admin/denuncias?q=global&status=reported');
        self::assertResponseIsSuccessful();
        $row = $queue->filterXPath('//tr[.//form[contains(@action, "' . $reportId . '")]]');
        self::assertSame('Receta para moderación', $row->filter('a')->text());
        self::assertStringContainsString('Visible before global moderation.', $row->text());
        self::assertStringContainsString('q=global', (string) $row->filter('form')->first()->attr('action'));
        $client->request('GET', '/');
        $token = $this->csrfToken($client, 'community_report_resolve');

        $client->request(
            'POST',
            '/api/admin/reports/' . $reportId,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $token,
            ],
            content: json_encode(['status' => 'reviewing'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(200);

        $client->request(
            'POST',
            '/api/admin/reports/' . $reportId,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $token,
            ],
            content: json_encode(['status' => 'resolved'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(200);

        self::assertFalse($visibility->isVisible('review', $reviewId));
        self::assertCount(0, $community->approvedReviewsForRecipe($recipeId));

        $secondReviewId = Uuid::v7()->toRfc4122();
        $connection->insert('recipe_review', [
            'id' => $secondReviewId,
            'user_id' => $reporter->id(),
            'recipe_id' => $recipeId,
            'rating' => 1,
            'body' => 'Legitimate negative opinion.',
            'status' => 'approved',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $secondReportResult = $moderation->createReport(
            $reporter->id(),
            'review',
            $secondReviewId,
            'other',
        );
        $secondReportId = $secondReportResult['id'];

        $client->request(
            'POST',
            '/api/admin/reports/' . $secondReportId,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $token,
            ],
            content: json_encode(['status' => 'rejected'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(200);

        self::assertTrue($visibility->isVisible('review', $secondReviewId));
        self::assertCount(1, $community->approvedReviewsForRecipe($recipeId));
    }

    private function createUser(string $email, array $roles = []): UserRecord
    {
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder', $roles);
        static::getContainer()->get(EntityManagerInterface::class)->persist($user);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return $user;
    }

    private function csrfToken(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $client->getRequest()->getSession()->set('_csrf/' . $id, $token);
        $client->getRequest()->getSession()->save();

        return $token;
    }
}
