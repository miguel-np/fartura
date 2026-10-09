<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Infrastructure\Session\SessionRegistry;
use App\User\Application\Notification\Mailer;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Application\Security\UserSecurityTokenService;
use App\User\Domain\Model\UserSecurityTokenType;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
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
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_USER')]
final class AccountSecurityController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly UserSecurityTokenService $tokenService,
        private readonly Mailer $mailer,
        private readonly SessionRegistry $sessionRegistry,
        private readonly TotpService $totp,
        private readonly TwoFactorSecretCipher $cipher,
        private readonly TokenStorageInterface $tokenStorage,
        #[Target('account_security')]
        private readonly RateLimiterFactoryInterface $accountSecurityLimiter,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $securityLogger,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: ['es' => '/es/cuenta/seguridad', 'gl' => '/gl/conta/seguridade'], name: 'account_security', methods: ['GET'])]
    public function index(Request $request, #[CurrentUser] UserRecord $user): Response
    {
        return $this->render('security/account.html.twig', [
            'user' => $user,
            'sessions' => $this->sessionRegistry->list($user->getUserId(), $request->getSession()->getId()),
        ]);
    }

    #[Route(path: ['es' => '/es/cuenta/seguridad/contrasena', 'gl' => '/gl/conta/seguridade/contrasena'], name: 'account_password_change', methods: ['POST'])]
    public function changePassword(Request $request, #[CurrentUser] UserRecord $user): Response
    {
        if (!$this->allowMutation($user, $request, 'account_password_change')) {
            return $this->redirectToRoute('account_security', [], 303);
        }

        $newPassword = (string) $request->request->get('new_password');
        $confirmation = (string) $request->request->get('new_password_confirmation');

        if (!$this->passwordHasher->isPasswordValid($user, (string) $request->request->get('current_password'))) {
            $this->addFlash('error', $this->translator->trans('account_security.current_password_invalid'));

            return $this->redirectToRoute('account_security', [], 303);
        }

        if (mb_strlen($newPassword) < 12 || $newPassword !== $confirmation) {
            $this->addFlash('error', $this->translator->trans('account_security.password_policy_invalid'));

            return $this->redirectToRoute('account_security', [], 303);
        }

        if (!$this->verifySecondFactor($request, $user)) {
            return $this->redirectToRoute('account_security', [], 303);
        }

        $revoked = $this->sessionRegistry->revokeAll($user->getUserId());
        $user->changePasswordHash($this->passwordHasher->hashPassword($user, $newPassword));
        $this->entityManager->flush();

        $this->securityLogger->notice('security.password_changed', [
            'user_id' => $user->getUserId(),
            'revoked_sessions' => $revoked,
        ]);

        $request->getSession()->clear();
        $this->tokenStorage->setToken(null);

        return $this->redirectToRoute('app_login', [], 303);
    }

    #[Route(path: ['es' => '/es/cuenta/seguridad/correo', 'gl' => '/gl/conta/seguridade/correo'], name: 'account_email_change', methods: ['POST'])]
    public function changeEmail(Request $request, #[CurrentUser] UserRecord $user): Response
    {
        if (!$this->allowMutation($user, $request, 'account_email_change')) {
            return $this->redirectToRoute('account_security', [], 303);
        }

        $newEmail = mb_strtolower(trim((string) $request->request->get('new_email')));
        if (!$this->passwordHasher->isPasswordValid($user, (string) $request->request->get('current_password'))) {
            $this->addFlash('error', $this->translator->trans('account_security.current_password_invalid'));

            return $this->redirectToRoute('account_security', [], 303);
        }

        if (false === filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            $this->addFlash('error', $this->translator->trans('account_security.email_invalid'));

            return $this->redirectToRoute('account_security', [], 303);
        }

        if ($newEmail === $user->email()) {
            $this->addFlash('error', $this->translator->trans('account_security.email_unchanged'));

            return $this->redirectToRoute('account_security', [], 303);
        }

        if (null !== $this->entityManager->getRepository(UserRecord::class)->findOneBy(['email' => $newEmail])) {
            $this->addFlash('error', $this->translator->trans('account_security.email_in_use'));

            return $this->redirectToRoute('account_security', [], 303);
        }

        if (!$this->verifySecondFactor($request, $user)) {
            return $this->redirectToRoute('account_security', [], 303);
        }

        $revoked = $this->sessionRegistry->revokeAll($user->getUserId());
        $user->changeEmail($newEmail);
        $this->entityManager->flush();

        $token = $this->tokenService->issue($user, UserSecurityTokenType::EmailVerification, new \DateInterval('P1D'));
        $url = $this->generateUrl('app_email_verify', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
        $emailQueued = true;
        try {
            $this->mailer->send(
                $user->email(),
                $this->translator->trans('auth_flow.email_verify_changed_subject'),
                $this->translator->trans('auth_flow.email_verify_changed_body', ['%url%' => $url]),
            );
        } catch (\RuntimeException $exception) {
            $emailQueued = false;
            $this->securityLogger->warning('security.email_verification_enqueue_failed', [
                'user_id' => $user->getUserId(),
                'exception_class' => $exception::class,
            ]);
        }

        $this->securityLogger->notice('security.email_changed', [
            'user_id' => $user->getUserId(),
            'revoked_sessions' => $revoked,
        ]);

        $request->getSession()->clear();
        $this->tokenStorage->setToken(null);
        if ($emailQueued) {
            $this->addFlash('success', $this->translator->trans('account_security.email_change_sent'));
        } else {
            $this->addFlash('error', $this->translator->trans('account_security.email_change_enqueue_failed'));
        }

        return $this->redirectToRoute('app_login', [], 303);
    }

    #[Route(path: ['es' => '/es/cuenta/seguridad/sesiones/{handle}/revocar', 'gl' => '/gl/conta/seguridade/sesions/{handle}/revogar'], name: 'account_session_revoke', requirements: ['handle' => '[a-f0-9]{36}'], methods: ['POST'])]
    public function revokeSession(string $handle, Request $request, #[CurrentUser] UserRecord $user): Response
    {
        if (!$this->isCsrfTokenValid('account_session_revoke_' . $handle, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $currentHandle = $this->sessionRegistry->register(
            $request->getSession()->getId(),
            $user->getUserId(),
            $request->headers->get('User-Agent'),
        );
        $revoked = $this->sessionRegistry->revoke($user->getUserId(), $handle);

        if ($revoked) {
            $this->securityLogger->notice('security.session_revoked', [
                'user_id' => $user->getUserId(),
                'current_session' => hash_equals($currentHandle, $handle),
            ]);
        }

        if (hash_equals($currentHandle, $handle)) {
            $request->getSession()->clear();
            $this->tokenStorage->setToken(null);

            return $this->redirectToRoute('app_login', [], 303);
        }

        $this->addFlash('success', $this->translator->trans($revoked ? 'account_security.session_revoked' : 'account_security.session_inactive'));

        return $this->redirectToRoute('account_security', [], 303);
    }

    #[Route(path: ['es' => '/es/cuenta/seguridad/sesiones/cerrar-todas', 'gl' => '/gl/conta/seguridade/sesions/cerrar-todas'], name: 'account_sessions_revoke_all', methods: ['POST'])]
    public function revokeAll(Request $request, #[CurrentUser] UserRecord $user): Response
    {
        if (!$this->isCsrfTokenValid('account_sessions_revoke_all', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $revoked = $this->sessionRegistry->revokeAll($user->getUserId());
        $user->revokeSessions();
        $this->entityManager->flush();

        $this->securityLogger->notice('security.sessions_revoked_all', [
            'user_id' => $user->getUserId(),
            'revoked_sessions' => $revoked,
        ]);

        $request->getSession()->clear();
        $this->tokenStorage->setToken(null);

        return $this->redirectToRoute('app_login', [], 303);
    }

    private function allowMutation(UserRecord $user, Request $request, string $csrfId): bool
    {
        if (!$this->isCsrfTokenValid($csrfId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $limit = $this->accountSecurityLimiter->create($user->getUserId() . '|' . ($request->getClientIp() ?? 'unknown'))->consume(1);
        if ($limit->isAccepted()) {
            return true;
        }

        $this->addFlash('error', $this->translator->trans('account_security.security_changes_limited'));

        return false;
    }

    private function verifySecondFactor(Request $request, UserRecord $user): bool
    {
        if (!$user->isTwoFactorEnabled()) {
            return true;
        }

        $code = trim((string) $request->request->get('second_factor'));
        $valid = false;
        if (preg_match('/^([A-F0-9]{5}-[A-F0-9]{5})$/i', $code)) {
            $valid = $user->consumeRecoveryCode($code);
        } elseif (preg_match('/^\d{6}$/', $code)) {
            $valid = $this->totp->verify($this->cipher->decrypt($user->getTwoFactorSecret()), $code);
        }

        if (!$valid) {
            $this->addFlash('error', $this->translator->trans('account_security.second_factor_invalid'));

            return false;
        }

        return true;
    }
}
