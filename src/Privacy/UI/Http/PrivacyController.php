<?php

declare(strict_types=1);

namespace AppPrivacyUIHttp;

use AppPrivacyApplicationPrivacyService;
use AppUserApplicationSecurityTotpService;
use AppUserApplicationSecurityTwoFactorSecretCipher;
use AppUserInfrastructurePersistenceDoctrineEntityUserRecord;
use PsrLogLoggerInterface;
use SymfonyBundleFrameworkBundleControllerAbstractController;
use SymfonyComponentDependencyInjectionAttributeAutowire;
use SymfonyComponentDependencyInjectionAttributeTarget;
use SymfonyComponentHttpFoundationJsonResponse;
use SymfonyComponentHttpFoundationRequest;
use SymfonyComponentHttpFoundationResponse;
use SymfonyComponentPasswordHasherHasherUserPasswordHasherInterface;
use SymfonyComponentRateLimiterRateLimiterFactoryInterface;
use SymfonyComponentRoutingAttributeRoute;
use SymfonyComponentSecurityCoreAuthenticationTokenStorageTokenStorageInterface;
use SymfonyComponentSecurityHttpAttributeCurrentUser;
use SymfonyComponentSecurityHttpAttributeIsGranted;

#[IsGranted('ROLE_USER')]
final class PrivacyController extends AbstractController
{
    public function __construct(
        private readonly PrivacyService $privacy,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TotpService $totp,
        private readonly TwoFactorSecretCipher $cipher,
        #[Target('account_security')]
        private readonly RateLimiterFactoryInterface $limiter,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $securityLogger,
    ) {}

    #[Route(path: ['es' => '/es/cuenta/privacidad', 'gl' => '/gl/conta/privacidade'], name: 'account_privacy', methods: ['GET'])]
    public function index(#[CurrentUser] UserRecord $user): Response
    {
        return $this->render('security/privacy.html.twig', ['user' => $user]);
    }

    #[Route(path: ['es' => '/es/cuenta/privacidad/exportar', 'gl' => '/gl/conta/privacidade/exportar'], name: 'account_privacy_export', methods: ['GET'])]
    public function export(#[CurrentUser] UserRecord $user): JsonResponse
    {
        $response = new JsonResponse($this->privacy->export($user));
        $response->headers->set(
            'Content-Disposition',
            sprintf('attachment; filename="fartura-data-%s.json"', $user->getUserId()),
        );
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    #[Route(path: ['es' => '/es/cuenta/privacidad/eliminar', 'gl' => '/gl/conta/privacidade/eliminar'], name: 'account_privacy_delete', methods: ['POST'])]
    public function delete(Request $request, #[CurrentUser] UserRecord $user): Response
    {
        if (!$this->isCsrfTokenValid('account_privacy_delete', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $limit = $this->limiter->create($user->getUserId() . '|' . ($request->getClientIp() ?? 'unknown'))->consume(1);
        if (!$limit->isAccepted()) {
            return $this->redirectToRoute('account_privacy', [], 303);
        }

        if (!$this->passwordHasher->isPasswordValid($user, (string) $request->request->get('current_password'))) {
            return $this->redirectToRoute('account_privacy', [], 303);
        }

        if ($user->isTwoFactorEnabled() && !$this->verifySecondFactor($request, $user)) {
            return $this->redirectToRoute('account_privacy', [], 303);
        }

        $userId = $user->getUserId();
        $this->privacy->deleteAccount($user);

        $this->securityLogger->notice('privacy.account_anonymized', ['user_id' => $userId]);

        $this->tokenStorage->setToken(null);
        $request->getSession()->clear();

        return $this->redirectToRoute('app_login', [], 303);
    }

    private function verifySecondFactor(Request $request, UserRecord $user): bool
    {
        $code = trim((string) $request->request->get('second_factor'));

        if (preg_match('/^([A-F0-9]{5}-[A-F0-9]{5})$/i', $code)) {
            return $user->consumeRecoveryCode($code);
        }

        if (preg_match('/^\d{6}$/', $code)) {
            return $this->totp->verify($this->cipher->decrypt($user->getTwoFactorSecret()), $code);
        }

        return false;
    }
}
