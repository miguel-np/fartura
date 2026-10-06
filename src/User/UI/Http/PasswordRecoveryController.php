<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Application\Notification\Mailer;
use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use DateInterval;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PasswordRecoveryController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly UserSecurityTokenService $tokenService,
        private readonly Mailer $mailer,
        #[Target('password_reset')]
        private readonly RateLimiterFactoryInterface $passwordResetLimiter,
    ) {}

    #[Route('/recuperar-contrasena', name: 'app_password_reset_request', methods: ['GET', 'POST'])]
    public function request(Request $request): Response
    {
        $email = trim((string) $request->request->get('email'));
        $message = null;

        if ($request->isMethod('POST')) {
            $limit = $this->passwordResetLimiter->create($this->rateLimitKey($email, $request))->consume(1);
            if (!$limit->isAccepted()) {
                return $this->render(
                    'security/password_reset_request.html.twig',
                    ['email' => $email, 'message' => 'Has realizado demasiadas solicitudes. Inténtalo de nuevo más tarde.'],
                    $this->rateLimitedResponse($limit->getRetryAfter()->getTimestamp() - time()),
                );
            }

            if (!$this->isCsrfTokenValid('password_reset_request', (string) $request->request->get('_token'))) {
                return $this->render(
                    'security/password_reset_request.html.twig',
                    ['email' => $email, 'message' => 'La sesión ha caducado. Vuelve a intentarlo.'],
                    new Response('', Response::HTTP_BAD_REQUEST),
                );
            }

            $normalizedEmail = mb_strtolower($email);
            $user = filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)
                ? $this->entityManager->getRepository(UserRecord::class)->findOneBy(['email' => $normalizedEmail])
                : null;

            if ($user instanceof UserRecord && $user->isActive() && $user->isEmailVerified()) {
                $token = $this->tokenService->issue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'));
                $url = $this->generateUrl(
                    'app_password_reset',
                    ['token' => $token],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                );

                $this->mailer->send(
                    $user->email(),
                    'Recupera tu contraseña | Fartura',
                    sprintf(
                        "Solicitaste restablecer la contraseña de tu cuenta de Fartura.\n\nAbre este enlace para elegir una nueva contraseña:\n\n%s\n\nEl enlace caduca en 1 hora y solo puede utilizarse una vez.\n\nSi no has solicitado este cambio, ignora este mensaje.",
                        $url,
                    ),
                );
            }

            $message = 'Si existe una cuenta con ese correo, recibirás un enlace para continuar. Revisa también la carpeta de spam.';
        }

        return $this->render('security/password_reset_request.html.twig', [
            'email' => $email,
            'message' => $message,
        ]);
    }

    #[Route(
        '/recuperar-contrasena/{token}',
        name: 'app_password_reset',
        requirements: ['token' => '[a-f0-9]{64}'],
        methods: ['GET', 'POST'],
    )]
    public function reset(string $token, Request $request): Response
    {
        if (!$this->tokenService->isUsable(UserSecurityTokenType::PasswordReset, $token)) {
            return $this->renderTokenExpired();
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('password_reset', (string) $request->request->get('_token'))) {
                return $this->render(
                    'security/password_reset.html.twig',
                    ['token' => $token, 'error' => 'La sesión ha caducado. Vuelve a intentarlo.'],
                    new Response('', Response::HTTP_BAD_REQUEST),
                );
            }

            $password = (string) $request->request->get('password');
            $confirmation = (string) $request->request->get('password_confirmation');

            if (mb_strlen($password) < 12 || $password !== $confirmation) {
                return $this->render(
                    'security/password_reset.html.twig',
                    ['token' => $token, 'error' => 'La nueva contraseña debe tener al menos 12 caracteres y coincidir en ambos campos.'],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            $user = $this->tokenService->consume(
                UserSecurityTokenType::PasswordReset,
                $token,
                function (UserRecord $user) use ($password): void {
                    $user->changePasswordHash($this->passwordHasher->hashPassword($user, $password));
                },
            );

            if (!$user instanceof UserRecord) {
                return $this->renderTokenExpired();
            }

            return $this->redirectToRoute('app_login', [], 303);
        }

        return $this->render('security/password_reset.html.twig', [
            'token' => $token,
            'error' => null,
        ]);
    }

    private function renderTokenExpired(): Response
    {
        return $this->render(
            'security/token_expired.html.twig',
            [],
            new Response('', Response::HTTP_GONE),
        );
    }

    private function rateLimitedResponse(int $retryAfter): Response
    {
        $retryAfter = max(1, $retryAfter);

        $response = new Response('', Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('Retry-After', (string) $retryAfter);

        return $response;
    }

    private function rateLimitKey(string $email, Request $request): string
    {
        return hash('sha256', mb_strtolower($email) . '|' . ($request->getClientIp() ?? 'unknown'));
    }
}
