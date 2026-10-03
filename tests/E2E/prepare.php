<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$databaseUrl = getenv('DATABASE_URL') ?: throw new RuntimeException('DATABASE_URL is required.');
$parts = parse_url($databaseUrl);
if (false === $parts || !isset($parts['host'], $parts['user'], $parts['path'])) {
    throw new RuntimeException('DATABASE_URL is invalid.');
}

$connection = DriverManager::getConnection([
    'driver' => 'pdo_pgsql',
    'host' => $parts['host'],
    'port' => $parts['port'] ?? 5432,
    'user' => $parts['user'],
    'password' => $parts['pass'] ?? '',
    'dbname' => ltrim($parts['path'], '/'),
]);

$adminRecoveryCodes = array_values(array_filter(array_map('trim', explode(',', getenv('E2E_ADMIN_RECOVERY_CODES') ?: 'AAAAA-BBBBB,CCCCC-DDDDD,EEEEE-FFFFF'))));
$appSecret = getenv('APP_SECRET') ?: throw new RuntimeException('APP_SECRET is required.');
$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
$key = hash('sha256', $appSecret, true);
$totpSecret = 'JBSWY3DPEHPK3PXP';
$encryptedTotp = [
    'nonce' => base64_encode($nonce),
    'ciphertext' => base64_encode(sodium_crypto_secretbox($totpSecret, $nonce, $key)),
];

$users = [
    [
        'email' => getenv('E2E_EDITOR_EMAIL') ?: 'e2e-editor@example.test',
        'password' => getenv('E2E_EDITOR_PASSWORD') ?: 'E2eEditor!123456',
        'roles' => ['ROLE_EDITOR'],
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => [],
        'two_factor_enabled' => false,
    ],
    [
        'email' => getenv('E2E_COMMUNITY_EMAIL') ?: 'e2e-community@example.test',
        'password' => getenv('E2E_COMMUNITY_PASSWORD') ?: 'E2eCommunity!123456',
        'roles' => [],
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => [],
        'two_factor_enabled' => false,
    ],
    [
        'email' => getenv('E2E_ADMIN_EMAIL') ?: 'e2e-admin@example.test',
        'password' => getenv('E2E_ADMIN_PASSWORD') ?: 'E2eAdmin!123456',
        'roles' => ['ROLE_ADMIN'],
        'two_factor_secret' => $encryptedTotp,
        'two_factor_recovery_codes' => array_map(static fn(string $code): string => password_hash($code, PASSWORD_DEFAULT), $adminRecoveryCodes),
        'two_factor_enabled' => true,
    ],
];

foreach ($users as $fixture) {
    $email = mb_strtolower($fixture['email']);
    $connection->executeStatement('DELETE FROM app_user WHERE email = :email', ['email' => $email]);
    $connection->insert('app_user', [
        'id' => Uuid::v7()->toRfc4122(),
        'email' => $email,
        'password_hash' => password_hash($fixture['password'], PASSWORD_BCRYPT),
        'roles' => json_encode(array_values(array_unique(array_merge(['ROLE_USER'], $fixture['roles']))), JSON_THROW_ON_ERROR),
        'is_active' => true,
        'two_factor_secret' => null === $fixture['two_factor_secret'] ? null : json_encode($fixture['two_factor_secret'], JSON_THROW_ON_ERROR),
        'two_factor_recovery_codes' => json_encode($fixture['two_factor_recovery_codes'], JSON_THROW_ON_ERROR),
        'two_factor_enabled' => $fixture['two_factor_enabled'] ? 1 : 0,
    ]);
}

$connection->close();
