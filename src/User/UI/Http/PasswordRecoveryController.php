<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Application\Notification\Mailer;
use App\User\Application\Security\AccountSecondFactorVerifier;
use App\User\Application\Security\InvalidRecoverySecondFactor;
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
use Symfony\Contracts\Translation\TranslatorInterface;

final class PasswordRecoveryController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly UserSecurityTokenService $tokenService,
        private readonly Mailer $mailer,
        private readonly AccountSecondFactorVerifier $secondFactorVerifier,
        #[Target('password_reset')]
        private readonly RateLimiterFactoryInterface $passwordResetLimiter,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $securityLogger,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: ['es' => '/recuperar-contrasena', 'gl' => '/gl/recuperar-contrasinal'], name: 'app_password_reset_request', methods: ['GET', 'POST'])]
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
                    ['email' => $email, 'message' => 'auth_flow.rate_limited', 'message_type' => 'error'],
                    $this->rateLimitedResponse($limit->getRetryAfter()->getTimestamp() - time()),
                );
            }

            if (!$this->isCsrfTokenValid('password_reset_request', (string) $request->request->get('_token'))) {
                return $this->render(
                    'security/password_reset_request.html.twig',
                    ['email' => $email, 'message' => 'auth_flow.session_expired', 'message_type' => 'error'],
                    new Response('', Response::HTTP_BAD_REQUEST),
                );
            }

            $normalizedEmail = mb_strtolower($email);
            if (false === filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
                return $this->render(
                    'security/password_reset_request.html.twig',
                    ['email' => $email, 'message' => 'registration.valid_email', 'message_type' => 'error'],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            $user = $this->entityManager->getRepository(UserRecord::class)->findOneBy(['email' => $normalizedEmail]);

            $token = $user instanceof UserRecord && $user->isActive() && $user->isEmailVerified()
                ? $this->tokenService->tryIssue($user, UserSecurityTokenType::PasswordReset, new DateInterval('PT1H'))
                : null;
            if ($user instanceof UserRecord && null !== $token) {
                $url = $this->generateUrl(
                    'app_password_reset',
                    ['token' => $token],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                );

                try {
                    $this->mailer->send(
                        $user->email(),
                        $this->translator->trans('auth_flow.email_password_reset_subject'),
                        $this->translator->trans('auth_flow.email_password_reset_body', ['%url%' => $url]),
                    );
                } catch (\RuntimeException) {
                    // The mailer records a sanitized operational error; keep the response indistinguishable.
                }
            }

            $message = 'auth_flow.password_reset_generic_success';
        }

        return $this->render('security/password_reset_request.html.twig', [
            'email' => $email,
            'message' => $message,
            'message_type' => $messageType,
        ]);
    }

    #[Route(
        path: ['es' => '/recuperar-contrasena/{token}', 'gl' => '/gl/recuperar-contrasinal/{token}'],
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
                        'error' => 'auth_flow.session_expired',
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
                        'error' => 'auth_flow.rate_limited',
                        'two_factor_required' => $user->isTwoFactorEnabled(),
                    ],
                    $this->rateLimitedResponse($limit->getRetryAfter()->getTimestamp() - time()),
                );
            }

            $password = (string) $request->request->get('password');
            $confirmation = (string) $request->request->get('password_confirmation');

            if (mb_strlen($password) < 12 || $password !== $confirmation) {
                return $this->render(
                    'security/password_reset.html.twig',
                    [
                        'token' => $token,
                        'error' => mb_strlen($password) < 12 ? 'registration.password_minimum' : 'auth_flow.password_confirmation_mismatch',
                        'two_factor_required' => $user->isTwoFactorEnabled(),
                    ],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            $secondFactor = (string) $request->request->get('second_factor');
            try {
                $consumedUser = $this->tokenService->consume(
                    UserSecurityTokenType::PasswordReset,
                    $token,
                    function (UserRecord $user) use ($password, $secondFactor): void {
                        if (!$this->secondFactorVerifier->verify($user, $secondFactor)) {
                            throw new InvalidRecoverySecondFactor();
                        }

                        $user->changePasswordHash($this->passwordHasher->hashPassword($user, $password));
                    },
                );
            } catch (InvalidRecoverySecondFactor) {
                $this->securityLogger->warning('security.password_recovery_second_factor_failed', [
                    'user_id' => $user->getUserId(),
                ]);

                return $this->render(
                    'security/password_reset.html.twig',
                    [
                        'token' => $token,
                        'error' => 'auth_flow.password_reset_second_factor_required',
                        'two_factor_required' => true,
                    ],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            if (!$consumedUser instanceof UserRecord) {
                return $this->renderTokenExpired();
            }

            $this->securityLogger->notice('security.password_recovered', [
                'user_id' => $consumedUser->getUserId(),
                'two_factor_verified' => $consumedUser->isTwoFactorEnabled(),
            ]);

            $this->addFlash('success', 'auth_flow.password_reset_success');

            return $this->redirectToRoute('app_login', [], 303);
        }

        return $this->render('security/password_reset.html.twig', [
            'token' => $token,
            'error' => null,
            'two_factor_required' => $user->isTwoFactorEnabled(),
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
