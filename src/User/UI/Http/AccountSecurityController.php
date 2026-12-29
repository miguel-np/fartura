<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Infrastructure\Session\SessionRegistry;
use App\User\Application\Notification\Mailer;
use App\User\Application\Security\AccountCredentialService;
use App\User\Application\Security\AccountSecurityChangeRejected;
use App\User\Application\Security\AccountSecurityRejection;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
        private readonly AccountCredentialService $credentials,
        private readonly Mailer $mailer,
        private readonly SessionRegistry $sessionRegistry,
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

        try {
            $this->credentials->changePassword(
                $user,
                (string) $request->request->get('current_password'),
                (string) $request->request->get('new_password'),
                (string) $request->request->get('new_password_confirmation'),
                (string) $request->request->get('second_factor'),
            );
        } catch (AccountSecurityChangeRejected $exception) {
            return $this->reject($request, $exception->reason);
        }

        $revoked = $this->revokeCommittedSessions($user);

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

        try {
            $token = $this->credentials->changeEmail(
                $user,
                (string) $request->request->get('current_password'),
                (string) $request->request->get('new_email'),
                (string) $request->request->get('second_factor'),
            );
        } catch (AccountSecurityChangeRejected $exception) {
            return $this->reject($request, $exception->reason);
        }

        $revoked = $this->revokeCommittedSessions($user);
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

        try {
            $this->credentials->revokeAllSessions($user);
        } catch (AccountSecurityChangeRejected $exception) {
            return $this->reject($request, $exception->reason);
        }

        $revoked = $this->revokeCommittedSessions($user);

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

    private function reject(Request $request, AccountSecurityRejection $reason): Response
    {
        if (AccountSecurityRejection::StaleSession === $reason) {
            $request->getSession()->clear();
            $this->tokenStorage->setToken(null);
            $this->addFlash('error', $this->translator->trans('auth_flow.session_expired'));

            return $this->redirectToRoute('app_login', [], 303);
        }

        $messageKey = match ($reason) {
            AccountSecurityRejection::CurrentPasswordInvalid => 'account_security.current_password_invalid',
            AccountSecurityRejection::PasswordPolicyInvalid => 'account_security.password_policy_invalid',
            AccountSecurityRejection::EmailInvalid => 'account_security.email_invalid',
            AccountSecurityRejection::EmailUnchanged => 'account_security.email_unchanged',
            AccountSecurityRejection::EmailInUse => 'account_security.email_in_use',
            AccountSecurityRejection::SecondFactorInvalid => 'account_security.second_factor_invalid',
        };
        $this->addFlash('error', $this->translator->trans($messageKey));

        return $this->redirectToRoute('account_security', [], 303);
    }

    private function revokeCommittedSessions(UserRecord $user): int
    {
        try {
            return $this->sessionRegistry->revokeAll($user->getUserId());
        } catch (\RuntimeException $exception) {
            // The committed account version is authoritative even if Redis cleanup fails.
            $this->securityLogger->warning('security.session_registry_cleanup_failed', [
                'user_id' => $user->getUserId(),
                'exception_class' => $exception::class,
            ]);

            return 0;
        }
    }
}
