<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class AbuseProtectionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Target('abuse_global_ip')]
        private readonly RateLimiterFactoryInterface $globalIpLimiter,
        #[Target('abuse_global_principal')]
        private readonly RateLimiterFactoryInterface $globalPrincipalLimiter,
        #[Target('abuse_search_ip')]
        private readonly RateLimiterFactoryInterface $searchIpLimiter,
        #[Target('abuse_search_principal')]
        private readonly RateLimiterFactoryInterface $searchPrincipalLimiter,
        #[Target('abuse_media_ip')]
        private readonly RateLimiterFactoryInterface $mediaIpLimiter,
        #[Target('abuse_media_principal')]
        private readonly RateLimiterFactoryInterface $mediaPrincipalLimiter,
        #[Target('abuse_mutation_ip')]
        private readonly RateLimiterFactoryInterface $mutationIpLimiter,
        #[Target('abuse_mutation_principal')]
        private readonly RateLimiterFactoryInterface $mutationPrincipalLimiter,
        private readonly TokenStorageInterface $tokenStorage,
        #[Autowire(service: 'monolog.logger.audit')]
        private readonly LoggerInterface $auditLogger,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => ['onController', 200],
        ];
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $surface = $this->surface($request);

        if (null === $surface) {
            return;
        }

        $ip = $request->getClientIp() ?? 'unknown';
        $surfaceIpKey = $this->hashKey($surface, 'ip', $ip);
        $globalIpKey = $this->hashKey('global', 'ip', $ip);
        $principal = $this->principal();
        $surfacePrincipalKey = null !== $principal
            ? $this->hashKey($surface, 'principal', $principal->getUserIdentifier())
            : null;
        $globalPrincipalKey = null !== $principal
            ? $this->hashKey('global', 'principal', $principal->getUserIdentifier())
            : null;

        $this->consume($surface, 'ip', $this->globalIpLimiter, $globalIpKey, $request, $principal?->getUserIdentifier());

        if (null !== $globalPrincipalKey) {
            $this->consume($surface, 'principal', $this->globalPrincipalLimiter, $globalPrincipalKey, $request, $principal->getUserIdentifier());
        }

        if ('search' === $surface) {
            $ipLimiter = $this->searchIpLimiter;
            $principalLimiter = $this->searchPrincipalLimiter;
        } elseif ('media' === $surface) {
            $ipLimiter = $this->mediaIpLimiter;
            $principalLimiter = $this->mediaPrincipalLimiter;
        } else {
            $ipLimiter = $this->mutationIpLimiter;
            $principalLimiter = $this->mutationPrincipalLimiter;
        }

        $this->consume($surface, 'ip', $ipLimiter, $surfaceIpKey, $request, $principal?->getUserIdentifier());

        if (null !== $surfacePrincipalKey) {
            $this->consume($surface, 'principal', $principalLimiter, $surfacePrincipalKey, $request, $principal->getUserIdentifier());
        }
    }

    private function consume(
        string $surface,
        string $scope,
        RateLimiterFactoryInterface $factory,
        string $key,
        Request $request,
        ?string $userIdentifier,
    ): void {
        $limit = $factory->create($key)->consume(1);

        if ($limit->isAccepted()) {
            return;
        }

        $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());

        $this->auditLogger->warning('abuse.rate_limited', [
            'surface' => $surface,
            'scope' => $scope,
            'route' => $request->attributes->get('_route'),
            'method' => $request->getMethod(),
            'ip_hash' => $this->hashKey('request', 'ip', $request->getClientIp() ?? 'unknown'),
            'user_hash' => null === $userIdentifier ? null : $this->hashKey('request', 'user', $userIdentifier),
            'retry_after' => $retryAfter,
        ]);

        $message = str_starts_with($request->getPathInfo(), '/api/')
            ? 'Too many requests. Try again later.'
            : 'Demasiadas solicitudes. Inténtalo de nuevo más tarde.';

        throw new TooManyRequestsHttpException($retryAfter, $message);
    }

    private function surface(Request $request): ?string
    {
        $route = (string) $request->attributes->get('_route', '');
        $path = $request->getPathInfo();

        if ($request->isMethod('HEAD') || $request->isMethod('OPTIONS')) {
            return null;
        }

        if (in_array($route, ['search_recipes', 'search_autocomplete'], true)) {
            return 'search';
        }

        if ('editor_media_upload' === $route || ('editorial_recipe_cover' === $route && $request->isMethod('POST') && 'upload' === $request->request->getString('cover_action'))) {
            return 'media';
        }

        if ($request->isMethodSafe()) {
            return null;
        }

        if (in_array($route, [
            'app_register',
            'app_password_reset_request',
            'app_password_reset',
            'app_email_verification_request',
            'app_login',
            'app_logout',
        ], true)) {
            return null;
        }

        if (
            str_starts_with($path, '/api/')
            || str_starts_with($route, 'community_')
            || str_starts_with($route, 'editor_')
            || str_starts_with($route, 'editorial_')
            || str_starts_with($route, 'admin_')
            || str_starts_with($route, 'app_admin_')
        ) {
            return 'mutation';
        }

        return null;
    }

    private function principal(): ?UserInterface
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return $user instanceof UserInterface ? $user : null;
    }

    private function hashKey(string $surface, string $scope, string $value): string
    {
        return hash('sha256', 'fartura-abuse|' . $surface . '|' . $scope . '|' . $value);
    }
}
