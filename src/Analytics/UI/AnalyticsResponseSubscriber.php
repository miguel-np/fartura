<?php

declare(strict_types=1);

namespace App\Analytics\UI;

use App\Analytics\Application\ProductAnalytics;
use App\Shared\Security\IdentifiableUserInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class AnalyticsResponseSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ProductAnalytics $analytics,
        private readonly TokenStorageInterface $tokenStorage,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onResponse',
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if ('POST' !== $request->getMethod() || $event->getResponse()->getStatusCode() >= Response::HTTP_BAD_REQUEST) {
            return;
        }

        $route = $request->attributes->get('_route');
        if (!is_string($route)) {
            return;
        }

        $userId = $this->userId();
        $sessionId = $request->hasSession() ? $request->getSession()->getId() : '';
        if ('' === $sessionId) {
            return;
        }

        $locale = $request->getLocale();

        try {
            if ('community_favorite_toggle' === $route) {
                $flash = $this->peekFlash($request);
                if ('community.favorite_added' === $flash) {
                    $this->analytics->record('favorite_added', $sessionId, $userId, [
                        'recipe_id' => $request->attributes->get('recipeId'),
                        'locale' => $locale,
                    ]);
                } elseif ('community.favorite_removed' === $flash) {
                    $this->analytics->record('favorite_removed', $sessionId, $userId, [
                        'recipe_id' => $request->attributes->get('recipeId'),
                        'locale' => $locale,
                    ]);
                }

                return;
            }

            if ('community_review_create' === $route && 'community.review_submitted' === $this->peekFlash($request)) {
                $this->analytics->record('review_published', $sessionId, $userId, [
                    'recipe_id' => $request->attributes->get('recipeId'),
                    'locale' => $locale,
                ]);

                return;
            }
        } catch (\Throwable) {
            // Product analytics must never break a user-facing response.
        }
    }

    private function userId(): ?string
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return $user instanceof IdentifiableUserInterface ? $user->getUserId() : null;
    }

    private function peekFlash(\Symfony\Component\HttpFoundation\Request $request): ?string
    {
        if (!$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();
        if (!$session instanceof Session) {
            return null;
        }

        foreach ($session->getFlashBag()->peekAll() as $messages) {
            foreach ($messages as $message) {
                if (is_string($message)) {
                    return $message;
                }
            }
        }

        return null;
    }
}
