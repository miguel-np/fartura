<?php

declare(strict_types=1);

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$kernel = new App\Kernel('test', true);
$kernel->boot();

$container = $kernel->getContainer();
$entityManager = $container->get(EntityManagerInterface::class);
$hasher = $container->get(UserPasswordHasherInterface::class);

$users = [
    ['email' => getenv('E2E_EDITOR_EMAIL') ?: 'e2e-editor@example.test', 'password' => getenv('E2E_EDITOR_PASSWORD') ?: 'E2eEditor!123456', 'roles' => ['ROLE_EDITOR']],
    ['email' => getenv('E2E_ADMIN_EMAIL') ?: 'e2e-admin@example.test', 'password' => getenv('E2E_ADMIN_PASSWORD') ?: 'E2eAdmin!123456', 'roles' => ['ROLE_ADMIN']],
];

foreach ($users as $fixture) {
    $email = mb_strtolower($fixture['email']);
    $user = $entityManager->getRepository(UserRecord::class)->findOneBy(['email' => $email]);

    if (!$user instanceof UserRecord) {
        $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder', $fixture['roles']);
        $entityManager->persist($user);
    }

    $user->changePasswordHash($hasher->hashPassword($user, $fixture['password']));
}

$entityManager->flush();
$kernel->shutdown();
