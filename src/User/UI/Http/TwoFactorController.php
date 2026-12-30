<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Infrastructure\Session\SessionRegistry;
use App\User\Application\Security\AccountSecurityChangeRejected;
use App\User\Application\Security\AccountSecurityRejection;
use App\User\Application\Security\AccountTwoFactorService;
use App\User\Application\Security\TotpService;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class TwoFactorController extends AbstractController
{
    public function __construct(
        private readonly AccountTwoFactorService $secondFactor,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly SessionRegistry $sessionRegistry,
        private readonly ProvisioningQrCode $provisioningQrCode,
        #[Target('two_factor')]
        private readonly RateLimiterFactoryInterface $twoFactorLimiter,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $securityLogger,
    ) {}

    #[Route(path: ['es' => '/es/cuenta/seguridad/2fa/configurar', 'gl' => '/gl/conta/seguridade/2fa/configurar'], name: 'account_2fa_setup', methods: ['GET', 'POST'])]
    #[Route('/admin/2fa/setup', name: 'app_admin_2fa_setup', methods: ['GET', 'POST'])]
    public function setup(
        Request $request,
        #[CurrentUser]
        UserRecord $user,
        TotpService $totp,
    ): Response {
        $adminRoute = 'app_admin_2fa_setup' === $request->attributes->get('_route');
        if ($adminRoute) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }
        if ($user->isTwoFactorEnabled()) {
            return $this->redirectToRoute($adminRoute ? 'app_admin_2fa_verify' : 'account_security');
        }

        $csrfId = $adminRoute ? '2fa_setup' : 'account_2fa_setup';
        $setupSecretKey = $adminRoute ? '_fartura_2fa_setup_secret' : '_fartura_account_2fa_setup_secret';
        $session = $request->getSession();
        $pending = $session->get($setupSecretKey);
        if (!is_string($pending)) {
            $pending = $totp->generateSecret();
            $session->set($setupSecretKey, $pending);
        }

        $provisioningUri = $totp->provisioningUri($pending, $user->email());

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($csrfId, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $limit = $this->twoFactorLimiter->create($this->rateKey($user, $request))->consume(1);
            if (!$limit->isAccepted()) {
                return $this->renderSetup($pending, $provisioningUri, $csrfId, 'two_factor.rate_limited', $this->rateLimitedResponse($limit->getRetryAfter()->getTimestamp() - time()));
            }

            try {
                $codes = $this->secondFactor->enable($user, (string) $request->request->get('current_password'), $pending, (string) $request->request->get('code'));
            } catch (AccountSecurityChangeRejected $exception) {
                if (AccountSecurityRejection::StaleSession === $exception->reason) {
                    return $this->expireSession($request);
                }
                return $this->renderSetup(
                    $pending,
                    $provisioningUri,
                    $csrfId,
                    AccountSecurityRejection::CurrentPasswordInvalid === $exception->reason ? 'two_factor.password_invalid' : 'two_factor.invalid',
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            $revoked = $this->revokeOtherSessions($user, $session->getId());
            $session->remove('_fartura_account_2fa_setup_secret');
            $session->remove('_fartura_2fa_setup_secret');
            $session->migrate(true);
            $session->set('_fartura_2fa_verified', true);
            $session->set('_fartura_session_version', $user->getSessionVersion());

            $this->securityLogger->notice('security.two_factor_enabled', [
                'user_id' => $user->getUserId(),
                'revoked_other_sessions' => $revoked,
            ]);

            return $this->render('security/2fa_recovery_codes.html.twig', ['codes' => $codes]);
        }

        return $this->renderSetup($pending, $provisioningUri, $csrfId);
    }

    #[Route(path: ['es' => '/es/cuenta/seguridad/2fa/verificar', 'gl' => '/gl/conta/seguridade/2fa/verificar'], name: 'account_2fa_verify', methods: ['GET', 'POST'])]
    #[Route('/admin/2fa/verify', name: 'app_admin_2fa_verify', methods: ['GET', 'POST'])]
    public function verify(
        Request $request,
        #[CurrentUser]
        UserRecord $user,
    ): Response {
        $adminRoute = 'app_admin_2fa_verify' === $request->attributes->get('_route');
        if ($adminRoute) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }
        if (!$user->isTwoFactorEnabled()) {
            return $this->redirectToRoute($adminRoute ? 'app_admin_2fa_setup' : 'account_security');
        }

        $csrfId = $adminRoute ? '2fa_verify' : 'account_2fa_verify';
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($csrfId, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $limit = $this->twoFactorLimiter->create($this->rateKey($user, $request))->consume(1);
            if (!$limit->isAccepted()) {
                return $this->render(
                    'security/2fa_verify.html.twig',
                    ['error' => 'two_factor.rate_limited', 'csrf_token_id' => $csrfId],
                    $this->rateLimitedResponse($limit->getRetryAfter()->getTimestamp() - time()),
                );
            }

            try {
                $usedRecoveryCode = $this->secondFactor->verify($user, (string) $request->request->get('code'));
            } catch (AccountSecurityChangeRejected $exception) {
                if (AccountSecurityRejection::StaleSession === $exception->reason) {
                    return $this->expireSession($request);
                }
                $this->securityLogger->warning('security.two_factor_failed', [
                    'user_id' => $user->getUserId(),
                ]);

                return $this->render(
                    'security/2fa_verify.html.twig',
                    ['error' => 'two_factor.invalid', 'csrf_token_id' => $csrfId],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            $request->getSession()->migrate(true);
            $request->getSession()->set('_fartura_2fa_verified', true);
            $request->getSession()->set('_fartura_session_version', $user->getSessionVersion());

            $this->securityLogger->notice('security.two_factor_verified', [
                'user_id' => $user->getUserId(),
                'recovery_code' => $usedRecoveryCode,
            ]);

            $target = $request->getSession()->remove('_fartura_2fa_return');
            if (!$adminRoute && is_string($target)) {
                return new RedirectResponse($target);
            }

            return $adminRoute ? new RedirectResponse('/admin') : $this->redirectToRoute('home');
        }

        return $this->render('security/2fa_verify.html.twig', ['error' => null, 'csrf_token_id' => $csrfId]);
    }

    #[Route(path: ['es' => '/es/cuenta/seguridad/2fa/desactivar', 'gl' => '/gl/conta/seguridade/2fa/desactivar'], name: 'account_2fa_disable', methods: ['POST'])]
    public function disable(
        Request $request,
        #[CurrentUser]
        UserRecord $user,
    ): Response {
        if (!$user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('account_security');
        }

        if (!$this->isCsrfTokenValid('account_2fa_disable', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $limit = $this->twoFactorLimiter->create($this->rateKey($user, $request))->consume(1);
        if (!$limit->isAccepted()) {
            $this->addFlash('error', 'two_factor.rate_limited');

            return $this->redirectToRoute('account_security', [], 303);
        }

        try {
            $this->secondFactor->disable($user, (string) $request->request->get('current_password'), (string) $request->request->get('code'));
        } catch (AccountSecurityChangeRejected $exception) {
            if (AccountSecurityRejection::StaleSession === $exception->reason) {
                return $this->expireSession($request);
            }
            $this->addFlash('error', AccountSecurityRejection::CurrentPasswordInvalid === $exception->reason ? 'two_factor.password_invalid' : 'two_factor.second_factor_invalid');

            return $this->redirectToRoute('account_security', [], 303);
        }

        $revoked = $this->revokeOtherSessions($user, $request->getSession()->getId());
        $request->getSession()->migrate(true);
        $request->getSession()->set('_fartura_2fa_verified', true);
        $request->getSession()->set('_fartura_session_version', $user->getSessionVersion());

        $this->securityLogger->notice('security.two_factor_disabled', [
            'user_id' => $user->getUserId(),
            'revoked_other_sessions' => $revoked,
        ]);

        return $this->redirectToRoute('account_security', [], 303);
    }

    private function renderSetup(
        #[\SensitiveParameter]
        string $secret,
        #[\SensitiveParameter]
        string $provisioningUri,
        string $csrfId,
        ?string $error = null,
        ?Response $response = null,
    ): Response {
        return $this->render('security/2fa_setup.html.twig', [
            'secret' => $secret,
            'provisioning_uri' => $provisioningUri,
            'provisioning_qr' => $this->provisioningQrCode->create($provisioningUri),
            'error' => $error,
            'csrf_token_id' => $csrfId,
        ], $response);
    }

    private function rateLimitedResponse(int $retryAfter): Response
    {
        return new Response('', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    private function revokeOtherSessions(UserRecord $user, string $currentSessionId): int
    {
        try {
            return $this->sessionRegistry->revokeAll($user->getUserId(), $currentSessionId);
        } catch (\RuntimeException $exception) {
            $this->securityLogger->warning('security.session_registry_cleanup_failed', [
                'user_id' => $user->getUserId(),
                'exception_class' => $exception::class,
            ]);

            return 0;
        }
    }

    private function expireSession(Request $request): Response
    {
        $request->getSession()->clear();
        $this->tokenStorage->setToken(null);
        $this->addFlash('error', 'auth_flow.session_expired');

        return $this->redirectToRoute('app_login', [], 303);
    }

    private function rateKey(UserRecord $user, Request $request): string
    {
        return $user->getUserId() . '|' . ($request->getClientIp() ?? 'unknown');
    }
}
