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
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RegistrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly CsrfTokenManagerInterface $csrfTokens,
        private readonly UserSecurityTokenService $tokenService,
        private readonly Mailer $mailer,
        private readonly TranslatorInterface $translator,
        #[Target('registration')]
        private readonly RateLimiterFactoryInterface $registrationLimiter,
    ) {}

    #[Route(path: ['es' => '/es/registro', 'gl' => '/gl/rexistro'], name: 'app_register', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $error = null;
        $email = trim((string) $request->request->get('email'));
        $publicName = trim((string) $request->request->get('public_name'));

        if ($request->isMethod('POST')) {
            $limit = $this->registrationLimiter->create($request->getClientIp() ?? 'unknown')->consume(1);
            if (!$limit->isAccepted()) {
                $response = $this->renderRegistrationForm($email, $publicName, 'auth_flow.rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
                $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

                return $response;
            }

            $token = new CsrfToken('registration', (string) $request->request->get('_token'));

            if (!$this->csrfTokens->isTokenValid($token)) {
                return $this->renderRegistrationForm($email, $publicName, 'registration.session_expired', 400);
            }

            $password = (string) $request->request->get('password');

            if ('' !== $publicName && mb_strlen($publicName) > 80) {
                $error = 'registration.display_name_required';
            } elseif ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'registration.valid_email';
            } elseif (mb_strlen($password) < 12) {
                $error = 'registration.password_minimum';
            } else {
                $existing = $this->entityManager->getRepository(UserRecord::class)->findOneBy(['email' => mb_strtolower($email)]);

                if (null !== $existing) {
                    return $this->render('registration/check_email.html.twig', ['email' => $email]);
                }

                $user = new UserRecord(Uuid::v7()->toRfc4122(), $email, 'placeholder');
                if ('' !== $publicName) {
                    $user->changePublicDisplayName($publicName);
                }
                $user->markEmailUnverified();
                $user->changePasswordHash($this->passwordHasher->hashPassword($user, $password));
                $this->entityManager->persist($user);
                $this->entityManager->flush();

                $verificationToken = $this->tokenService->issue($user, UserSecurityTokenType::EmailVerification, new \DateInterval('P1D'));
                $verificationUrl = $this->generateUrl('app_email_verify', ['token' => $verificationToken], UrlGeneratorInterface::ABSOLUTE_URL);

                try {
                    $this->mailer->send(
                        $user->email(),
                        $this->translator->trans('registration.verify_email_subject', [], 'messages', $request->getLocale()),
                        $this->translator->trans('registration.verify_email_body', ['%url%' => $verificationUrl], 'messages', $request->getLocale()),
                    );
                } catch (\RuntimeException) {
                    // The mailer records a sanitized operational error; the public response remains generic.
                }

                return $this->render('registration/check_email.html.twig', ['email' => $email]);
            }

            return $this->renderRegistrationForm($email, $publicName, $error, 422);
        }

        return $this->renderRegistrationForm($email, $publicName, $error);
    }

    private function renderRegistrationForm(string $email, string $publicName, ?string $error, int $status = 200): Response
    {
        return $this->render('registration/register.html.twig', [
            'email' => $email,
            'public_name' => $publicName,
            'error' => $error,
        ], new Response('', $status));
    }
}
