<?php

declare(strict_types=1);

namespace App\Privacy\Application\Query;

final readonly class AccountExportSubject
{
    /** @param list<string> $roles */
    public function __construct(
        public string $id,
        public string $email,
        public bool $emailVerified,
        public ?string $publicDisplayName,
        public bool $active,
        public array $roles,
    ) {}
}
