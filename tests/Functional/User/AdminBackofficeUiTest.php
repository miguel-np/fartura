<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Review\Application\CommunityService;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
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
        $community = static::getContainer()->get(CommunityService::class);
        $openReports = array_filter(
            $community->reports(),
            static fn(array $report): bool => in_array($report['status'], ['reported', 'reviewing'], true),
        );
        self::assertSame((string) count($community->pendingReviews()), $statValues->eq(0)->text());
        self::assertSame((string) count($openReports), $statValues->eq(1)->text());
        self::assertAnySelectorTextContains('.backoffice__card', 'Gestión editorial');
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
