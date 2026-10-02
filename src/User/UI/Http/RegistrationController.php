<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Application\Notification\Mailer;
use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class RegistrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly CsrfTokenManagerInterface $csrfTokens,
        private readonly UserSecurityTokenService $tokenService,
        private readonly Mailer $mailer,
        #[Target('registration')]
        private readonly RateLimiterFactoryInterface $registrationLimiter,
    ) {}

    #[Route('/registro', name: 'app_register', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $error = null;
        $email = trim((string) $request->request->get('email'));

        if ($request->isMethod('POST')) {
            $limit = $this->registrationLimiter->create($request->getClientIp() ?? 'unknown')->consume(1);
            if (!$limit->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many registration attempts.');
            }

            $token = new CsrfToken('registration', (string) $request->request->get('_token'));

            if (!$this->csrfTokens->isTokenValid($token)) {
                return $this->renderRegistrationForm($email, 'La sesión ha caducado. Vuelve a intentarlo.', 400);
            }

            $password = (string) $request->request->get('password');

            if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Introduce una dirección de correo electrónico válida.';
            } elseif (mb_strlen($password) < 12) {
                $error = 'La contraseña debe tener al menos 12 caracteres.';
            } else {
                $existing = $this->entityManager->getRepository(UserRecord::class)->findOneBy(['email' => mb_strtolower($email)]);

                if (null !== $existing) {
                    return $this->renderRegistrationForm($email, 'No se ha podido crear la cuenta con ese correo electrónico.', 409);
                }

                $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder');
                $user->markEmailUnverified();
                $user->changePasswordHash($this->passwordHasher->hashPassword($user, $password));
                $this->entityManager->persist($user);
                $this->entityManager->flush();

                $verificationToken = $this->tokenService->issue($user, UserSecurityTokenType::EmailVerification, new \DateInterval('P1D'));
                $verificationUrl = $this->generateUrl('app_email_verify', ['token' => $verificationToken], UrlGeneratorInterface::ABSOLUTE_URL);

                $this->mailer->send(
                    $user->email(),
                    'Verifica tu correo electrónico | Fartura',
                    sprintf(
                        "Confirma tu cuenta de Fartura abriendo este enlace:\n\n%s\n\nEl enlace caduca en 24 horas.\n\nSi no has creado esta cuenta, ignora este mensaje.",
                        $verificationUrl,
                    ),
                );

                return $this->render('registration/check_email.html.twig', ['email' => $user->email()]);
            }

            return $this->renderRegistrationForm($email, $error, 422);
        }

        return $this->renderRegistrationForm($email, $error);
    }

    private function renderRegistrationForm(string $email, ?string $error, int $status = 200): Response
    {
        return $this->render('registration/register.html.twig', [
            'email' => $email,
            'error' => $error,
        ], new Response('', $status));
    }
}
