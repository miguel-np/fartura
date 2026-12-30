<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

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
        self::assertCount(3, $statValues);
        $connection = static::getContainer()->get(Connection::class);
        self::assertSame((string) $connection->fetchOne("SELECT COUNT(*) FROM recipe_review WHERE status = 'pending'"), $statValues->eq(0)->text());
        self::assertSame((string) $connection->fetchOne("SELECT COUNT(*) FROM content_report WHERE status IN ('reported', 'reviewing')"), $statValues->eq(1)->text());
        self::assertSelectorTextContains('.backoffice__stats a[href="/es/admin/opiniones"]', 'Abrir cola de opiniones');
        self::assertSelectorTextContains('.backoffice__stats a[href="/es/admin/denuncias"]', 'Abrir cola de denuncias');
        self::assertSelectorTextContains('.backoffice__stats a[href="/es/editor/recetas"]', 'Abrir gestión editorial');
        self::assertSelectorTextContains('.backoffice__stats article:last-child .backoffice__stat-label', 'Gestión editorial');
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
