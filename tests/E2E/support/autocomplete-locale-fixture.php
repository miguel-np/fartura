<?php

declare(strict_types=1);

use App\Kernel;
use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$parts = parse_url(getenv('DATABASE_URL') ?: '');
$database = is_array($parts) ? ltrim($parts['path'] ?? '', '/') : '';
$publisher = getenv('FARTURA_PUBLISHER_USER_ID');
$email = getenv('E2E_EDITOR_EMAIL');
$isolatedDatabase = 'fartura_test' === $database || ('fartura' === $database && 'true' === getenv('GITHUB_ACTIONS') && 'ci-fixture-secret' === getenv('APP_SECRET'));
if ('test' !== getenv('APP_ENV') || !is_array($parts) || '127.0.0.1' !== ($parts['host'] ?? null) || !$isolatedDatabase
    || '00000000-0000-7000-8000-000000000042' !== $publisher || !is_string($email) || !str_ends_with($email, '@example.test')
    || 3 !== $argc || !in_array($argv[1], ['seed', 'hide-competitor', 'retire'], true) || 1 !== preg_match('/^[a-f0-9]{12}$/D', $argv[2])) {
    throw new RuntimeException('An isolated autocomplete fixture is required.');
}

$connection = DriverManager::getConnection([
    'driver' => 'pdo_pgsql',
    'host' => $parts['host'],
    'port' => $parts['port'] ?? 5432,
    'user' => $parts['user'] ?? '',
    'password' => $parts['pass'] ?? '',
    'dbname' => $database,
]);
if (!$connection->fetchOne('SELECT 1 FROM app_user WHERE id = :id AND email = :email', ['id' => $publisher, 'email' => $email])) {
    throw new RuntimeException('The isolated publisher is unavailable.');
}

$token = $argv[2];
$slugA = 'autocomplete-a-' . $token;
$slugB = 'autocomplete-b-' . $token;
$kernel = new Kernel('test', false);
$kernel->boot();
$recipes = $kernel->getContainer()->get('test.service_container')->get(RecipeRepository::class);

try {
    if ('seed' === $argv[1]) {
        $publish = static function (string $slug, string $title, string $translationSlug, string $translationTitle) use ($publisher, $recipes): Recipe {
            $version = (new RecipeVersionFactory())->draftVersion([
                'title' => $title,
                'ingredients' => [['reference' => 'patata', 'quantity' => '1', 'unit' => 'ud']],
                'steps' => [['instruction' => 'Preparar.']],
            ]);
            $recipe = Recipe::create(RecipeId::fromString(Uuid::v7()->toRfc4122()), Slug::fromString($slug), $publisher, $version);
            $recipes->save($recipe);
            $recipe->publishVersion(1);
            $recipes->publish($recipe, 1, 'es');
            $recipes->saveTranslation($recipe, new RecipeLocalization(
                $recipe->id(),
                1,
                'gl',
                Slug::fromString($translationSlug),
                $translationTitle,
                'Receita sintética.',
                [['position' => 1, 'reference' => 'patata', 'preparation' => null]],
                [['position' => 1, 'instruction' => 'Preparar.']],
            ), true);

            return $recipe;
        };
        $publish($slugA, 'Receta competidora ES ' . $token, $slugB, 'Receita competidora GL ' . $token);
        $recipe = $publish($slugB, 'Caldo de proba ES ' . $token, $slugA, 'Caldo de proba GL ' . $token);
        echo json_encode(['id' => $recipe->id()->value(), 'slugEs' => $slugB, 'slugGl' => $slugA], JSON_THROW_ON_ERROR);
    } else {
        $slugs = 'hide-competitor' === $argv[1] ? [$slugA] : [$slugA, $slugB];
        foreach ($slugs as $slug) {
            $id = $connection->fetchOne('SELECT id FROM recipe WHERE author_id = :author AND slug = :slug AND deleted_at IS NULL', ['author' => $publisher, 'slug' => $slug]);
            if (is_string($id)) {
                if ('hide-competitor' === $argv[1]) {
                    $connection->executeStatement(
                        "INSERT INTO content_moderation (target_type, target_id, visibility, updated_at) VALUES ('recipe', :id, 'hidden', CURRENT_TIMESTAMP)",
                        ['id' => $id],
                    );
                } else {
                    $recipes->softDelete(RecipeId::fromString($id), $publisher);
                }
            }
        }
    }
} finally {
    $kernel->shutdown();
    $connection->close();
}
