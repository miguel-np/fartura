<?php

declare(strict_types=1);

putenv('DATABASE_URL=postgresql://fartura:fartura@127.0.0.1:5432/fartura?serverVersion=17');

$command = [
    PHP_BINARY,
    __DIR__ . '/console',
    'importmap:install',
];

$escapedCommand = implode(' ', array_map('escapeshellarg', $command));
passthru($escapedCommand, $exitCode);

exit($exitCode);
