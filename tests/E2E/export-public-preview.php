<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if ('test' !== getenv('APP_ENV') || 4 !== $argc) {
    throw new RuntimeException('Run the public preview exporter in the isolated browser test environment.');
}

$parts = parse_url(getenv('DATABASE_URL') ?: '');
$publisher = getenv('FARTURA_PUBLISHER_USER_ID');
$email = getenv('E2E_EDITOR_EMAIL');
$database = is_array($parts) ? ltrim($parts['path'] ?? '', '/') : '';
$isolatedDatabase = 'fartura_test' === $database || ('fartura' === $database && 'true' === getenv('GITHUB_ACTIONS') && 'ci-fixture-secret' === getenv('APP_SECRET'));
if (!is_array($parts) || '127.0.0.1' !== ($parts['host'] ?? null) || !$isolatedDatabase
    || '00000000-0000-7000-8000-000000000042' !== $publisher || !is_string($email)
    || !str_ends_with($email, '@example.test')) {
    throw new RuntimeException('The isolated publisher fixture is required.');
}

$connection = DriverManager::getConnection([
    'driver' => 'pdo_pgsql',
    'host' => $parts['host'],
    'port' => $parts['port'] ?? 5432,
    'user' => $parts['user'] ?? '',
    'password' => $parts['pass'] ?? '',
    'dbname' => $database,
]);
$user = $connection->fetchAssociative('SELECT public_display_name FROM app_user WHERE id = :id AND email = :email', ['id' => $publisher, 'email' => $email]);
if (false === $user) {
    throw new RuntimeException('The synthetic publisher is unavailable.');
}

try {
    $connection->update('app_user', ['public_display_name' => 'Autor de demostración'], ['id' => $publisher]);
    $command = ['python3', dirname(__DIR__, 2) . '/scripts/public_preview_export.py', '--origin', $argv[1], '--revision', $argv[2], '--output', $argv[3], '--public-dir', dirname(__DIR__, 2) . '/public'];
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    if (!is_resource($process) || 0 !== proc_close($process)) {
        throw new RuntimeException('Public preview export failed.');
    }
} finally {
    $connection->update('app_user', ['public_display_name' => $user['public_display_name']], ['id' => $publisher]);
    $connection->close();
}
