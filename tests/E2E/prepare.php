<?php

declare(strict_types=1);

use App\Kernel;
use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if ('test' !== getenv('APP_ENV')) {
    throw new RuntimeException('Run the browser fixtures with APP_ENV=test.');
}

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
    'editor' => [
        'email' => getenv('E2E_EDITOR_EMAIL') ?: 'e2e-editor@example.test',
        'password' => getenv('E2E_EDITOR_PASSWORD') ?: 'E2eEditor!123456',
        'roles' => ['ROLE_EDITOR'],
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => [],
        'two_factor_enabled' => false,
    ],
    'community' => [
        'email' => getenv('E2E_COMMUNITY_EMAIL') ?: 'e2e-community@example.test',
        'password' => getenv('E2E_COMMUNITY_PASSWORD') ?: 'E2eCommunity!123456',
        'roles' => [],
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => [],
        'two_factor_enabled' => false,
    ],
    'admin' => [
        'email' => getenv('E2E_ADMIN_EMAIL') ?: 'e2e-admin@example.test',
        'password' => getenv('E2E_ADMIN_PASSWORD') ?: 'E2eAdmin!123456',
        'roles' => ['ROLE_ADMIN'],
        'two_factor_secret' => $encryptedTotp,
        'two_factor_recovery_codes' => array_map(static fn(string $code): string => password_hash($code, PASSWORD_DEFAULT), $adminRecoveryCodes),
        'two_factor_enabled' => true,
    ],
];

// Match the CI serial suite's three attempts without sharing limiter keys or mutable state.
foreach (['editor' => 'editor', 'author' => 'community', 'reviewer' => 'community', 'admin' => 'admin', 'translation' => 'editor', 'security' => 'community', 'two-factor' => 'community', 'email-change' => 'community', 'sessions' => 'community', 'qr-account' => 'community', 'qr-admin' => 'admin', 'community-lifecycle' => 'community', 'reporter-review' => 'community', 'reporter-content' => 'community', 'report-moderator' => 'admin', 'collection-layout' => 'community', 'profile-feedback' => 'community', 'review-feedback' => 'community', 'opinions-es' => 'community', 'opinions-gl' => 'community'] as $actor => $role) {
    for ($retry = 0; $retry < 3; ++$retry) {
        $fixture = $users[$role];
        if ('qr-admin' === $actor) {
            $fixture['two_factor_secret'] = null;
            $fixture['two_factor_recovery_codes'] = [];
            $fixture['two_factor_enabled'] = false;
        }
        $at = strrpos($fixture['email'], '@');
        if (false === $at) {
            throw new RuntimeException('Invalid fixture email.');
        }
        $fixture['email'] = substr($fixture['email'], 0, $at) . '+serial-' . $actor . '-' . $retry . substr($fixture['email'], $at);
        $users['serial-' . $actor . '-' . $retry] = $fixture;
    }
}

$publisherId = getenv('FARTURA_PUBLISHER_USER_ID') ?: throw new RuntimeException('FARTURA_PUBLISHER_USER_ID is required for the single browser publisher.');
if (!Uuid::isValid($publisherId)) {
    throw new RuntimeException('The browser publisher identity is not a valid UUID.');
}
$publisherId = Uuid::fromString($publisherId)->toRfc4122();

$fixtureUserIds = [];
foreach ($users as $role => $fixture) {
    $email = mb_strtolower($fixture['email']);
    $userId = $connection->fetchOne('SELECT id FROM app_user WHERE email = ?', [$email]);
    $user = [
        'email' => $email,
        'password_hash' => password_hash($fixture['password'], PASSWORD_BCRYPT),
        'roles' => json_encode(array_values(array_unique(array_merge(['ROLE_USER'], $fixture['roles']))), JSON_THROW_ON_ERROR),
        'is_active' => true,
        'email_verified_at' => gmdate('Y-m-d H:i:s'),
        'two_factor_secret' => null === $fixture['two_factor_secret'] ? null : json_encode($fixture['two_factor_secret'], JSON_THROW_ON_ERROR),
        'two_factor_recovery_codes' => json_encode($fixture['two_factor_recovery_codes'], JSON_THROW_ON_ERROR),
        'two_factor_enabled' => $fixture['two_factor_enabled'] ? 1 : 0,
    ];

    if ('editor' === $role && false !== $userId && $publisherId !== (string) $userId) {
        throw new RuntimeException('The isolated editor fixture has a different identity. Reset its isolated database.');
    }
    if (false === $userId) {
        $userId = 'editor' === $role ? $publisherId : Uuid::v7()->toRfc4122();
        $connection->insert('app_user', ['id' => $userId] + $user);
    } else {
        $connection->update('app_user', $user, ['id' => $userId]);
    }

    $fixtureUserIds[$role] = (string) $userId;
}

$connection->close();

$kernel = new Kernel('test', false);
$kernel->boot();
$recipes = $kernel->getContainer()->get('test.service_container')->get(RecipeRepository::class);

$recipeId = RecipeId::fromString('00000000-0000-7000-8000-000000000001');
if (null === $recipes->get($recipeId)) {
    $version = (new RecipeVersionFactory())->draftVersion([
        'title' => 'Tortilla de patatas para pruebas de navegador',
        'servings' => 4,
        'ingredients' => [
            ['reference' => 'patata', 'quantity' => '500', 'unit' => 'g'],
            ['reference' => 'sal', 'quantity' => '0.001', 'unit' => 'kg'],
        ],
        'steps' => [['instruction' => 'Cocer las patatas hasta que estén tiernas.']],
    ]);

    $recipe = Recipe::create(
        $recipeId,
        Slug::fromString('tortilla-e2e'),
        $fixtureUserIds['editor'],
        $version,
    );
    $recipe->publishVersion(1);
    $recipes->publish($recipe, 1, 'es');
}

$kernel->shutdown();
