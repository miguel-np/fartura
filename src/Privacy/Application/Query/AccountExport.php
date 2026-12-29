<?php

declare(strict_types=1);

namespace App\Privacy\Application\Query;

final readonly class AccountExport
{
    public function __construct(private AccountExportReader $reader) {}

    /** @return array<string, mixed> */
    public function export(AccountExportSubject $subject): array
    {
        return [
            'schema_version' => 1,
            'generated_at' => gmdate(DATE_ATOM),
            'account' => [
                'id' => $subject->id,
                'email' => $subject->email,
                'email_verified' => $subject->emailVerified,
                'public_display_name' => $subject->publicDisplayName,
                'active' => $subject->active,
                'roles' => $subject->roles,
            ],
            ...$this->reader->read($subject->id),
            'omitted_sensitive_data' => [
                'password_hashes',
                'two_factor_secrets',
                'session_identifiers',
                'temporary_security_tokens',
            ],
        ];
    }
}
