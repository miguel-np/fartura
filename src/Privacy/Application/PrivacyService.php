<?php

declare(strict_types=1);

namespace App\Privacy\Application;

use App\Media\Application\Port\ObjectStorage;
use App\Shared\Infrastructure\Session\SessionRegistry;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class PrivacyService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ObjectStorage $storage,
        private readonly SessionRegistry $sessionRegistry,
    ) {}

    public function deleteAccount(UserRecord $user): void
    {
        $connection = $this->entityManager->getConnection();
        $userId = $user->getUserId();

        foreach ($this->mediaObjectsForUser($connection, $userId) as $path) {
            $this->storage->delete($path);
        }

        $this->sessionRegistry->revokeAll($userId);

        $connection->transactional(function () use ($connection, $user): void {
            $userId = $user->getUserId();
            $connection->executeStatement(
                'DELETE FROM recipe_collection_item
                 WHERE collection_id IN (SELECT id FROM recipe_collection WHERE user_id = :user_id)',
                ['user_id' => $userId],
            );
            $connection->executeStatement('DELETE FROM recipe_collection WHERE user_id = :user_id', ['user_id' => $userId]);
            $connection->executeStatement('DELETE FROM recipe_favorite WHERE user_id = :user_id', ['user_id' => $userId]);
            $connection->executeStatement('DELETE FROM media_asset WHERE uploader_id = :user_id', ['user_id' => $userId]);
            $connection->executeStatement('DELETE FROM user_security_token WHERE user_id = :user_id', ['user_id' => $userId]);
            $connection->executeStatement(
                "UPDATE product_analytics_event SET user_id = NULL, actor_type = 'anonymous' WHERE user_id = :user_id",
                ['user_id' => $userId],
            );

            $user->anonymizeForDeletion();
            $this->entityManager->flush();
        });
    }

    /** @return list<string> */
    private function mediaObjectsForUser(Connection $connection, string $userId): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT original_path, variants FROM media_asset WHERE uploader_id = :user_id',
            ['user_id' => $userId],
        );

        $paths = [];
        foreach ($rows as $row) {
            $paths[] = (string) $row['original_path'];
            foreach ($this->decodeJson((string) $row['variants']) as $variant) {
                if (is_array($variant) && isset($variant['path']) && is_string($variant['path'])) {
                    $paths[] = $variant['path'];
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $json): array
    {
        if ('' === $json) {
            return [];
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
