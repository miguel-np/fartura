<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Application\Notification\Mailer;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use DateInterval;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
        private readonly TotpService $totp,
        private readonly TwoFactorSecretCipher $cipher,
        #[Target('password_reset')]
        private readonly RateLimiterFactoryInterface $passwordResetLimiter,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $securityLogger,
    ) {}

    #[Route('/recuperar-contrasena', name: 'app_password_reset_request', methods: ['GET', 'POST'])]
    public function request(Request $request): Response
    {
        $email = trim((string) $request->request->get('email'));
        $message = null;
        $messageType = 'success';

        if ($request->isMethod('POST')) {
            $limit = $this->passwordResetLimiter->create($this->rateLimitKey($email, $request))->consume(1);
            if (!$limit->isAccepted()) {
                return $this->render(
                    'security/password_reset_request.html.twig',
                    ['email' => $email, 'message' => 'Has realizado demasiadas solicitudes. Inténtalo de nuevo más tarde.', 'message_type' => 'error'],
                    $this->rateLimitedResponse($limit->getRetryAfter()->getTimestamp() - time()),
                );
            }

            if (!$this->isCsrfTokenValid('password_reset_request', (string) $request->request->get('_token'))) {
                return $this->render(
                    'security/password_reset_request.html.twig',
                    ['email' => $email, 'message' => 'La sesión ha caducado. Vuelve a intentarlo.', 'message_type' => 'error'],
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

                try {
                    $this->mailer->send(
                        $user->email(),
                        'Recupera tu contraseña | Fartura',
                        sprintf(
                            "Solicitaste restablecer la contraseña de tu cuenta de Fartura.\n\nAbre este enlace para elegir una nueva contraseña:\n\n%s\n\nEl enlace caduca en 1 hora y solo puede utilizarse una vez.\n\nSi no has solicitado este cambio, ignora este mensaje.",
                            $url,
                        ),
                    );
                } catch (\RuntimeException) {
                    // The mailer records a sanitized operational error; keep the response indistinguishable.
                }
            }

            $message = 'Si existe una cuenta con ese correo, recibirás un enlace para continuar. Revisa también la carpeta de spam.';
        }

        return $this->render('security/password_reset_request.html.twig', [
            'email' => $email,
            'message' => $message,
            'message_type' => $messageType,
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
        $user = $this->tokenService->findUser(UserSecurityTokenType::PasswordReset, $token);
        if (!$user instanceof UserRecord) {
            return $this->renderTokenExpired();
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('password_reset', (string) $request->request->get('_token'))) {
                return $this->render(
                    'security/password_reset.html.twig',
                    [
                        'token' => $token,
                        'error' => 'La sesión ha caducado. Vuelve a intentarlo.',
                        'two_factor_required' => $user->isTwoFactorEnabled(),
                    ],
                    new Response('', Response::HTTP_BAD_REQUEST),
                );
            }

            $limit = $this->passwordResetLimiter->create(hash('sha256', $token))->consume(1);
            if (!$limit->isAccepted()) {
                return $this->render(
                    'security/password_reset.html.twig',
                    [
                        'token' => $token,
                        'error' => 'Has realizado demasiados intentos. Inténtalo más tarde.',
                        'two_factor_required' => $user->isTwoFactorEnabled(),
                    ],
                    new Response('', Response::HTTP_TOO_MANY_REQUESTS),
                );
            }

            if ($user->isTwoFactorEnabled() && !$this->verifySecondFactor($user, (string) $request->request->get('second_factor'))) {
                $this->securityLogger->warning('security.password_recovery_second_factor_failed', [
                    'user_id' => $user->getUserId(),
                ]);

                return $this->render(
                    'security/password_reset.html.twig',
                    [
                        'token' => $token,
                        'error' => 'Necesitas verificar el segundo factor para restablecer esta cuenta.',
                        'two_factor_required' => true,
                    ],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            $password = (string) $request->request->get('password');
            $confirmation = (string) $request->request->get('password_confirmation');

            if (mb_strlen($password) < 12 || $password !== $confirmation) {
                return $this->render(
                    'security/password_reset.html.twig',
                    [
                        'token' => $token,
                        'error' => 'La nueva contraseña debe tener al menos 12 caracteres y coincidir en ambos campos.',
                        'two_factor_required' => $user->isTwoFactorEnabled(),
                    ],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            $consumedUser = $this->tokenService->consume(
                UserSecurityTokenType::PasswordReset,
                $token,
                function (UserRecord $user) use ($password): void {
                    $user->changePasswordHash($this->passwordHasher->hashPassword($user, $password));
                },
            );

            if (!$consumedUser instanceof UserRecord) {
                return $this->renderTokenExpired();
            }

            $this->securityLogger->notice('security.password_recovered', [
                'user_id' => $consumedUser->getUserId(),
                'two_factor_verified' => $consumedUser->isTwoFactorEnabled(),
            ]);

            return $this->redirectToRoute('app_login', [], 303);
        }

        return $this->render('security/password_reset.html.twig', [
            'token' => $token,
            'error' => null,
            'two_factor_required' => $user->isTwoFactorEnabled(),
        ]);
    }

    private function verifySecondFactor(UserRecord $user, string $code): bool
    {
        $code = trim($code);
        if ('' === $code) {
            return false;
        }

        if (preg_match('/^([A-F0-9]{5}-[A-F0-9]{5})$/i', $code)) {
            return $user->consumeRecoveryCode($code);
        }

        if (preg_match('/^\d{6}$/', $code)) {
            return $this->totp->verify($this->cipher->decrypt($user->getTwoFactorSecret()), $code);
        }

        return false;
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
