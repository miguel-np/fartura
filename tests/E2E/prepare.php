<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$connection = DriverManager::getConnection([
    'driver' => 'pdo_pgsql',
    'url' => getenv('DATABASE_URL') ?: throw new RuntimeException('DATABASE_URL is required.'),
]);

$users = [
    ['email' => getenv('E2E_EDITOR_EMAIL') ?: 'e2e-editor@example.test', 'password' => getenv('E2E_EDITOR_PASSWORD') ?: 'E2eEditor!123456', 'roles' => ['ROLE_EDITOR']],
    ['email' => getenv('E2E_ADMIN_EMAIL') ?: 'e2e-admin@example.test', 'password' => getenv('E2E_ADMIN_PASSWORD') ?: 'E2eAdmin!123456', 'roles' => ['ROLE_ADMIN']],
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
    ]);
}

$connection->close();
