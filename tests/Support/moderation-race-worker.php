<?php

declare(strict_types=1);

use App\Review\Application\ModerationService;
use App\Review\Infrastructure\Persistence\Doctrine\DoctrineModerationWriteRepository;
use Doctrine\DBAL\DriverManager;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Standalone child process, invoked only by the synthetic integration test.
try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $connection = DriverManager::getConnection($input['connection']);
    $connection->executeStatement("SET statement_timeout = '10s'");
    $connection->fetchOne("SELECT set_config('application_name', :name, false)", ['name' => $input['name']]);
    $service = new ModerationService(new DoctrineModerationWriteRepository($connection));
    $service->resolveReport($input['admin'], $input['report'], 'rejected');
    $connection->close();
    exit(0);
} catch (Throwable $exception) {
    // Do not dump connection parameters or token-bearing data.
    fwrite(STDERR, $exception::class . PHP_EOL);
    exit(1);
}
