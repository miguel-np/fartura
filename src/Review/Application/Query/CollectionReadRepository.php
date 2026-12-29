<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

interface CollectionReadRepository
{
    /** @return list<array{id: string, name: string, created_at: string, item_count: int}> */
    public function listForOwner(string $ownerId): array;

    /** @return array{id: string, name: string, created_at: string, items: list<array{recipe_id: string, slug: string, title: string, content_locale: string}>}|null */
    public function findForOwner(string $ownerId, string $collectionId, string $locale): ?array;
}
