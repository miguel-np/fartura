<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class AdminTwoFactorController extends AbstractController
{
    #[Route('/admin/2fa/setup', name: 'app_admin_2fa_setup', methods: ['GET', 'POST'])]
    public function setup(Request $request, #[CurrentUser] UserRecord $user, TotpService $totp, TwoFactorSecretCipher $cipher, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        if ($user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('app_admin_2fa_verify');
        }

        $session = $request->getSession();
        $pending = $session->get('_fartura_2fa_setup_secret');
        if (!is_string($pending)) {
            $pending = $totp->generateSecret();
            $session->set('_fartura_2fa_setup_secret', $pending);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('2fa_setup', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }

            if (!$totp->verify($pending, (string) $request->request->get('code'))) {
                return $this->render('security/2fa_setup.html.twig', [
                    'secret' => $pending,
                    'provisioning_uri' => $totp->provisioningUri($pending, $user->email()),
                    'error' => 'El código no es válido.',
                ], new Response('', Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $codes = [];
            $hashes = [];
            for ($i = 0; $i < 10; ++$i) {
                $code = strtoupper(bin2hex(random_bytes(5)));
                $codes[] = substr($code, 0, 5) . '-' . substr($code, 5, 5);
                $hashes[] = password_hash($codes[$i], PASSWORD_DEFAULT);
            }

            $user->enableTwoFactor($cipher->encrypt($pending), $hashes);
            $entityManager->flush();
            $session->remove('_fartura_2fa_setup_secret');
            $session->set('_fartura_2fa_verified', true);
            $session->set('_fartura_session_version', $user->getSessionVersion());

            return $this->render('security/2fa_recovery_codes.html.twig', ['codes' => $codes]);
        }

        return $this->render('security/2fa_setup.html.twig', [
            'secret' => $pending,
            'provisioning_uri' => $totp->provisioningUri($pending, $user->email()),
            'error' => null,
        ]);
    }

    #[Route('/admin/2fa/verify', name: 'app_admin_2fa_verify', methods: ['GET', 'POST'])]
    public function verify(Request $request, #[CurrentUser] UserRecord $user, TotpService $totp, TwoFactorSecretCipher $cipher, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        if (!$user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('app_admin_2fa_setup');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('2fa_verify', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $code = trim((string) $request->request->get('code'));
            $valid = false;
            $usedRecoveryCode = false;

            if (preg_match('/^([A-F0-9]{5}-[A-F0-9]{5})$/i', $code)) {
                $valid = $user->consumeRecoveryCode($code);
                $usedRecoveryCode = $valid;
            } else {
                $valid = $totp->verify($cipher->decrypt($user->getTwoFactorSecret()), $code);
            }

            if ($valid) {
                if ($usedRecoveryCode) {
                    $entityManager->flush();
                }
                $request->getSession()->set('_fartura_2fa_verified', true);
                $request->getSession()->set('_fartura_session_version', $user->getSessionVersion());
                return new \Symfony\Component\HttpFoundation\RedirectResponse('/admin');
            }

            return $this->render('security/2fa_verify.html.twig', ['error' => 'two_factor.invalid'], new Response('', Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $this->render('security/2fa_verify.html.twig', ['error' => null]);
    }
}
