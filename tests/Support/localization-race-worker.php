<?php

declare(strict_types=1);

use App\Kernel;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use Doctrine\ORM\EntityManagerInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    if ('test' !== getenv('APP_ENV')) {
        exit(2);
    }
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $kernel = new Kernel('test', false);
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $connection = $container->get(EntityManagerInterface::class)->getConnection();
    $connection->executeStatement("SET statement_timeout = '10s'");
    $connection->fetchOne("SELECT set_config('application_name', :name, false)", ['name' => $input['name']]);
    $repository = $container->get(RecipeLocalizationRepository::class);
    try {
        $repository->save(new RecipeLocalization(
            RecipeId::fromString($input['recipe']),
            1,
            'gl',
            Slug::fromString($input['slug']),
            'Synthetic late translation edit',
            null,
            [['position' => 1, 'reference' => 'ingrediente', 'preparation' => null]],
            [['position' => 1, 'instruction' => 'Preparar.']],
        ));
        echo "saved\n";
    } catch (InvalidArgumentException) {
        echo "rejected\n";
    }
    $kernel->shutdown();
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class . PHP_EOL);
    exit(1);
}
