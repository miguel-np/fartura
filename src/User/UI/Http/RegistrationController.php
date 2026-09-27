<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class RegistrationController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly CsrfTokenManagerInterface $csrfTokens,
    ) {}

    #[Route('/registro', name: 'app_register', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $token = new CsrfToken('registration', (string) $request->request->get('_token'));
            if (!$this->csrfTokens->isTokenValid($token)) {
                return new Response('Invalid CSRF token.', 400);
            }

            $email = trim((string) $request->request->get('email'));
            $password = (string) $request->request->get('password');
            if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($password) < 12) {
                return new Response('Invalid registration data.', 422);
            }

            assert('' !== $email);

            $existing = $this->entityManager->getRepository(UserRecord::class)->findOneBy(['email' => mb_strtolower($email)]);
            if (null !== $existing) {
                return new Response('Unable to create account.', 409);
            }

            $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder');
            $user->changePasswordHash($this->passwordHasher->hashPassword($user, $password));
            $this->entityManager->persist($user);
            $this->entityManager->flush();

            return new Response('Account created.', 201);
        }

        return new Response(
            '<!doctype html><html lang="es"><body><main><h1>Crear cuenta</h1>'
            . '<form method="post"><input type="hidden" name="_token" value="' . htmlspecialchars($this->csrfTokens->getToken('registration')->getValue(), ENT_QUOTES) . '">'
            . '<label>Email <input type="email" name="email" autocomplete="email" required></label>'
            . '<label>Contraseña <input type="password" name="password" autocomplete="new-password" minlength="12" required></label>'
            . '<button type="submit">Crear cuenta</button></form></main></body></html>',
        );
    }
}
