<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onResponse',
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        $request = $event->getRequest();
        $sensitiveTwoFactorSetup = in_array($request->attributes->get('_route'), ['account_2fa_setup', 'app_admin_2fa_setup'], true);
        $tokenBearing = in_array($request->attributes->get('_route'), ['app_password_reset', 'app_email_verify', 'editor_media_csrf'], true);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set(
            'Referrer-Policy',
            $sensitiveTwoFactorSetup || $tokenBearing
                ? 'no-referrer'
                : 'strict-origin-when-cross-origin',
        );
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $policy = "default-src 'self'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'";
        $nonce = $request->attributes->get('fartura_editorial_nonce');
        if (is_string($nonce) && 1 === preg_match('/^[A-Za-z0-9+\/]{32}$/D', $nonce)) {
            $policy .= "; script-src 'self' 'nonce-" . $nonce . "'";
            $response->headers->set('Cache-Control', 'private, no-store');
        }
        $response->headers->set('Content-Security-Policy', $policy);

        // Token routes and setup GET/POST (including recovery codes) contain authentication secrets.
        if ($sensitiveTwoFactorSetup || $tokenBearing) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
    }
}
