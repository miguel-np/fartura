<?php

declare(strict_types=1);

use App\Kernel;
use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Only the isolated integration test invokes this child process.
try {
    if ('test' !== getenv('APP_ENV')) {
        exit(2);
    }
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $kernel = new Kernel('test', false);
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $manager = $container->get(EntityManagerInterface::class);
    $connection = $manager->getConnection();
    $connection->executeStatement("SET statement_timeout = '10s'");
    $connection->fetchOne("SELECT set_config('application_name', :name, false)", ['name' => $input['name']]);
    $tokens = $container->get(UserSecurityTokenService::class);
    $result = $tokens->consume(UserSecurityTokenType::PasswordReset, $input['token'], static function (UserRecord $user): void {
        $user->changePasswordHash('synthetic competing credential');
    });
    echo null === $result ? "rejected\n" : "consumed\n";
    $kernel->shutdown();
    exit(0);
} catch (Throwable $exception) {
    // Never print the token or connection parameters in diagnostic output.
    fwrite(STDERR, $exception::class . PHP_EOL);
    exit(1);
}
