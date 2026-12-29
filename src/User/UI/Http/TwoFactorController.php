<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Infrastructure\Session\SessionRegistry;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class TwoFactorController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly SessionRegistry $sessionRegistry,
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
        TwoFactorSecretCipher $cipher,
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

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($csrfId, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $limit = $this->twoFactorLimiter->create($this->rateKey($user, $request))->consume(1);
            if (!$limit->isAccepted()) {
                return $this->render('security/2fa_setup.html.twig', [
                    'secret' => $pending,
                    'provisioning_uri' => $totp->provisioningUri($pending, $user->email()),
                    'error' => 'two_factor.rate_limited',
                    'csrf_token_id' => $csrfId,
                ], new Response('', Response::HTTP_TOO_MANY_REQUESTS));
            }

            $currentPassword = (string) $request->request->get('current_password');
            if (!$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
                return $this->render('security/2fa_setup.html.twig', [
                    'secret' => $pending,
                    'provisioning_uri' => $totp->provisioningUri($pending, $user->email()),
                    'error' => 'two_factor.password_invalid',
                    'csrf_token_id' => $csrfId,
                ], new Response('', Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            if (!$totp->verify($pending, (string) $request->request->get('code'))) {
                return $this->render('security/2fa_setup.html.twig', [
                    'secret' => $pending,
                    'provisioning_uri' => $totp->provisioningUri($pending, $user->email()),
                    'error' => 'two_factor.invalid',
                    'csrf_token_id' => $csrfId,
                ], new Response('', Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $codes = $this->generateRecoveryCodes();
            $hashes = array_map(
                static fn(string $code): string => password_hash($code, PASSWORD_DEFAULT),
                $codes,
            );

            $user->enableTwoFactor($cipher->encrypt($pending), $hashes);
            $this->entityManager->flush();

            $revoked = $this->sessionRegistry->revokeAll($user->getUserId(), $session->getId());
            $session->remove('_fartura_account_2fa_setup_secret');
            $session->remove('_fartura_2fa_setup_secret');
            $session->set('_fartura_2fa_verified', true);
            $session->set('_fartura_session_version', $user->getSessionVersion());

            $this->securityLogger->notice('security.two_factor_enabled', [
                'user_id' => $user->getUserId(),
                'revoked_other_sessions' => $revoked,
            ]);

            return $this->render('security/2fa_recovery_codes.html.twig', ['codes' => $codes]);
        }

        return $this->render('security/2fa_setup.html.twig', [
            'secret' => $pending,
            'provisioning_uri' => $totp->provisioningUri($pending, $user->email()),
            'error' => null,
            'csrf_token_id' => $csrfId,
        ]);
    }

    #[Route(path: ['es' => '/es/cuenta/seguridad/2fa/verificar', 'gl' => '/gl/conta/seguridade/2fa/verificar'], name: 'account_2fa_verify', methods: ['GET', 'POST'])]
    #[Route('/admin/2fa/verify', name: 'app_admin_2fa_verify', methods: ['GET', 'POST'])]
    public function verify(
        Request $request,
        #[CurrentUser]
        UserRecord $user,
        TotpService $totp,
        TwoFactorSecretCipher $cipher,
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
                    new Response('', Response::HTTP_TOO_MANY_REQUESTS),
                );
            }

            $code = trim((string) $request->request->get('code'));
            $valid = false;
            $usedRecoveryCode = false;

            if (preg_match('/^([A-F0-9]{5}-[A-F0-9]{5})$/i', $code)) {
                $valid = $user->consumeRecoveryCode($code);
                $usedRecoveryCode = $valid;
            } elseif (preg_match('/^\d{6}$/', $code)) {
                $valid = $totp->verify($cipher->decrypt($user->getTwoFactorSecret()), $code);
            }

            if (!$valid) {
                $this->securityLogger->warning('security.two_factor_failed', [
                    'user_id' => $user->getUserId(),
                ]);

                return $this->render(
                    'security/2fa_verify.html.twig',
                    ['error' => 'two_factor.invalid', 'csrf_token_id' => $csrfId],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            if ($usedRecoveryCode) {
                $this->entityManager->flush();
            }

            $request->getSession()->migrate(true);
            $request->getSession()->set('_fartura_2fa_verified', true);
            $request->getSession()->set('_fartura_session_version', $user->getSessionVersion());

            $this->securityLogger->notice('security.two_factor_verified', [
                'user_id' => $user->getUserId(),
                'recovery_code' => $usedRecoveryCode,
            ]);

            return $adminRoute ? new RedirectResponse('/admin') : $this->redirectToRoute('home');
        }

        return $this->render('security/2fa_verify.html.twig', ['error' => null, 'csrf_token_id' => $csrfId]);
    }

    #[Route(path: ['es' => '/es/cuenta/seguridad/2fa/desactivar', 'gl' => '/gl/conta/seguridade/2fa/desactivar'], name: 'account_2fa_disable', methods: ['POST'])]
    public function disable(
        Request $request,
        #[CurrentUser]
        UserRecord $user,
        TotpService $totp,
        TwoFactorSecretCipher $cipher,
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

        if (!$this->passwordHasher->isPasswordValid($user, (string) $request->request->get('current_password'))) {
            $this->addFlash('error', 'two_factor.password_invalid');

            return $this->redirectToRoute('account_security', [], 303);
        }

        $code = trim((string) $request->request->get('code'));
        $usedRecoveryCode = preg_match('/^([A-F0-9]{5}-[A-F0-9]{5})$/i', $code);
        $valid = $usedRecoveryCode
            ? $user->consumeRecoveryCode($code)
            : $totp->verify($cipher->decrypt($user->getTwoFactorSecret()), $code);

        if (!$valid) {
            $this->addFlash('error', 'two_factor.second_factor_invalid');

            return $this->redirectToRoute('account_security', [], 303);
        }

        $sessionId = $request->getSession()->getId();
        $user->disableTwoFactor();
        $this->entityManager->flush();
        $revoked = $this->sessionRegistry->revokeAll($user->getUserId(), $sessionId);

        $request->getSession()->set('_fartura_2fa_verified', true);
        $request->getSession()->set('_fartura_session_version', $user->getSessionVersion());

        $this->securityLogger->notice('security.two_factor_disabled', [
            'user_id' => $user->getUserId(),
            'revoked_other_sessions' => $revoked,
        ]);

        return $this->redirectToRoute('account_security', [], 303);
    }

    /** @return list<string> */
    private function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < 10; ++$i) {
            $raw = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5, 5);
        }

        return $codes;
    }

    private function rateKey(UserRecord $user, Request $request): string
    {
        return $user->getUserId() . '|' . ($request->getClientIp() ?? 'unknown');
    }
}
