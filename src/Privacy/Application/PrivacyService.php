<?php

declare(strict_types=1);

namespace App\Privacy\Application;

use App\Media\Application\Port\ObjectStorage;
use App\Shared\Infrastructure\Session\SessionRegistry;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class PrivacyService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ObjectStorage $storage,
        private readonly SessionRegistry $sessionRegistry,
    ) {}

    /** @return array<string, mixed> */
    public function export(UserRecord $user): array
    {
        $connection = $this->entityManager->getConnection();
        $userId = $user->getUserId();

        $recipes = $connection->fetchAllAssociative(
            'SELECT id::text AS id, slug, author_id::text AS author_id FROM recipe WHERE author_id = :user_id ORDER BY id',
            ['user_id' => $userId],
        );

        $recipeIds = array_map(
            static fn(array $recipe): string => (string) $recipe['id'],
            $recipes,
        );

        $recipeData = [];
        if ([] !== $recipeIds) {
            $localizations = $connection->executeQuery(
                'SELECT recipe_id::text AS recipe_id, version_id::text AS version_id, locale, slug, title, description, ingredient_text, step_text, is_published, published_at, modified_at
                 FROM recipe_localization WHERE recipe_id IN (:recipe_ids) ORDER BY recipe_id, locale, version_id',
                ['recipe_ids' => $recipeIds],
                ['recipe_ids' => ArrayParameterType::STRING],
            )->fetchAllAssociative();

            $slugs = $connection->executeQuery(
                'SELECT recipe_id::text AS recipe_id, locale, slug, is_current, is_public, created_at
                 FROM recipe_localized_slug WHERE recipe_id IN (:recipe_ids) ORDER BY recipe_id, locale, created_at',
                ['recipe_ids' => $recipeIds],
                ['recipe_ids' => ArrayParameterType::STRING],
            )->fetchAllAssociative();

            foreach ($recipes as $recipe) {
                $id = (string) $recipe['id'];
                $recipeData[] = [
                    'id' => $id,
                    'slug' => (string) $recipe['slug'],
                    'author_id' => (string) $recipe['author_id'],
                    'localizations' => array_values(array_filter(
                        $localizations,
                        static fn(array $row): bool => (string) $row['recipe_id'] === $id,
                    )),
                    'slug_history' => array_values(array_filter(
                        $slugs,
                        static fn(array $row): bool => (string) $row['recipe_id'] === $id,
                    )),
                ];
            }
        }

        $favorites = $connection->fetchAllAssociative(
            'SELECT recipe_id::text AS recipe_id, created_at FROM recipe_favorite WHERE user_id = :user_id ORDER BY created_at',
            ['user_id' => $userId],
        );

        $collections = $connection->fetchAllAssociative(
            'SELECT id::text AS id, name, created_at FROM recipe_collection WHERE user_id = :user_id ORDER BY created_at',
            ['user_id' => $userId],
        );

        foreach ($collections as &$collection) {
            $collection['items'] = $connection->fetchAllAssociative(
                'SELECT recipe_id::text AS recipe_id, created_at FROM recipe_collection_item WHERE collection_id = :collection_id ORDER BY created_at',
                ['collection_id' => (string) $collection['id']],
            );
        }
        unset($collection);

        $reviews = $connection->fetchAllAssociative(
            'SELECT id::text AS id, recipe_id::text AS recipe_id, rating, body, status, created_at
             FROM recipe_review WHERE user_id = :user_id ORDER BY created_at',
            ['user_id' => $userId],
        );

        $reports = $connection->fetchAllAssociative(
            'SELECT id::text AS id, target_type, target_id::text AS target_id, reason, status, resolution_note, created_at, resolved_at
             FROM content_report WHERE reporter_id = :user_id ORDER BY created_at',
            ['user_id' => $userId],
        );

        $media = $connection->fetchAllAssociative(
            'SELECT id::text AS id, original_path, mime_type, width, height, byte_size, status, variants, created_at, updated_at
             FROM media_asset WHERE uploader_id = :user_id ORDER BY created_at',
            ['user_id' => $userId],
        );

        foreach ($media as &$asset) {
            $asset['variants'] = $this->decodeJson((string) $asset['variants']);
        }
        unset($asset);

        return [
            'schema_version' => 1,
            'generated_at' => gmdate(DATE_ATOM),
            'account' => [
                'id' => $userId,
                'email' => $user->email(),
                'email_verified' => $user->isEmailVerified(),
                'public_display_name' => $user->publicDisplayName(),
                'active' => $user->isActive(),
                'roles' => $user->getRoles(),
            ],
            'recipes' => $recipeData,
            'favorites' => $favorites,
            'collections' => $collections,
            'reviews' => $reviews,
            'reports' => $reports,
            'media' => $media,
            'omitted_sensitive_data' => [
                'password_hashes',
                'two_factor_secrets',
                'session_identifiers',
                'temporary_security_tokens',
            ],
        ];
    }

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
