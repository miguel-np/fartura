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
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EmailVerificationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserSecurityTokenService $tokenService,
        private readonly Mailer $mailer,
        #[Target('email_verification')]
        private readonly RateLimiterFactoryInterface $emailVerificationLimiter,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: ['es' => '/verificar-email/{token}', 'gl' => '/gl/verificar-correo/{token}'], name: 'app_email_verify', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function verify(string $token): Response
    {
        $user = $this->tokenService->consume(
            UserSecurityTokenType::EmailVerification,
            $token,
            static function (UserRecord $user): void {
                $user->verifyEmail();
            },
        );

        if (!$user instanceof UserRecord) {
            return $this->render(
                'security/token_expired.html.twig',
                [],
                new Response('', Response::HTTP_GONE),
            );
        }

        return $this->render('security/email_verified.html.twig', ['email' => $user->email()]);
    }

    #[Route(path: ['es' => '/verificar-email', 'gl' => '/gl/verificar-correo'], name: 'app_email_verification_request', methods: ['GET', 'POST'])]
    public function request(Request $request): Response
    {
        $email = trim((string) $request->request->get('email'));
        $message = null;
        $messageType = 'success';

        if ($request->isMethod('POST')) {
            $limit = $this->emailVerificationLimiter->create($this->rateLimitKey($email, $request))->consume(1);
            if (!$limit->isAccepted()) {
                return $this->render(
                    'security/email_verification_request.html.twig',
                    ['email' => $email, 'message' => 'auth_flow.rate_limited', 'message_type' => 'error'],
                    $this->rateLimitedResponse($limit->getRetryAfter()->getTimestamp() - time()),
                );
            }

            if (!$this->isCsrfTokenValid('email_verification_request', (string) $request->request->get('_token'))) {
                return $this->render(
                    'security/email_verification_request.html.twig',
                    ['email' => $email, 'message' => 'auth_flow.session_expired', 'message_type' => 'error'],
                    new Response('', Response::HTTP_BAD_REQUEST),
                );
            }

            $normalizedEmail = mb_strtolower($email);
            if (false === filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
                return $this->render(
                    'security/email_verification_request.html.twig',
                    ['email' => $email, 'message' => 'registration.valid_email', 'message_type' => 'error'],
                    new Response('', Response::HTTP_UNPROCESSABLE_ENTITY),
                );
            }

            $user = $this->entityManager->getRepository(UserRecord::class)->findOneBy(['email' => $normalizedEmail]);

            $token = $user instanceof UserRecord && $user->isActive() && !$user->isEmailVerified()
                ? $this->tokenService->tryIssue($user, UserSecurityTokenType::EmailVerification, new DateInterval('P1D'))
                : null;
            if ($user instanceof UserRecord && null !== $token) {
                $url = $this->generateUrl(
                    'app_email_verify',
                    ['token' => $token],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                );

                try {
                    $this->mailer->send(
                        $user->email(),
                        $this->translator->trans('registration.verify_email_subject'),
                        sprintf(
                            $this->translator->trans('registration.verify_email_body', ['%url%' => $url]),
                            $url,
                        ),
                    );
                } catch (\RuntimeException) {
                    // The mailer records a sanitized operational error; keep the response indistinguishable.
                }
            }

            $message = 'auth_flow.email_verification_generic_success';
        }

        return $this->render('security/email_verification_request.html.twig', [
            'email' => $email,
            'message' => $message,
            'message_type' => $messageType,
        ]);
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
