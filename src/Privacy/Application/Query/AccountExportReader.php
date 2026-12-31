<?php

declare(strict_types=1);

namespace App\Privacy\Application\Query;

interface AccountExportReader
{
    /**
     * Read only the account's own records and associations.
     *
     * @return array{recipes: list<array<string, mixed>>, favorites: list<array<string, mixed>>, collections: list<array<string, mixed>>, reviews: list<array<string, mixed>>, ratings: list<array<string, mixed>>, reports: list<array<string, mixed>>, media: list<array<string, mixed>>}
     */
    public function read(string $userId): array;
}
