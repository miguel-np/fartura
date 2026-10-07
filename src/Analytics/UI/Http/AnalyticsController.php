<?php

declare(strict_types=1);

namespace App\Analytics\UI\Http;

use App\Analytics\Application\ProductAnalytics;
use App\Shared\Security\IdentifiableUserInterface;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\PayloadTooLargeHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class AnalyticsController extends AbstractController
{
    public function __construct(
        private readonly ProductAnalytics $analytics,
        #[Target('analytics_ingest')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {}

    #[Route('/api/analytics/events', name: 'product_analytics_events', methods: ['POST'], format: 'json')]
    public function __invoke(
        Request $request,
        #[CurrentUser]
        ?IdentifiableUserInterface $user,
    ): JsonResponse {
        if ($request->headers->getInt('Content-Length', 0) > 8192) {
            throw new PayloadTooLargeHttpException('Product analytics payload is too large.');
        }

        $limit = $this->limiter->create(($request->getClientIp() ?? 'unknown') . '|' . ($user?->getUserId() ?? 'anonymous'))->consume(1);
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(
                max(1, $limit->getRetryAfter()->getTimestamp() - time()),
                'Too many analytics events. Try again later.',
            );
        }

        try {
            $payload = $request->toArray();
        } catch (\JsonException) {
            throw new UnprocessableEntityHttpException('Product analytics payload must be valid JSON.');
        }

        $eventName = $payload['event'] ?? null;
        $schemaVersion = $payload['schema_version'] ?? 1;
        $properties = $payload['properties'] ?? [];

        if (!is_string($eventName) || !is_int($schemaVersion) || !is_array($properties)) {
            throw new UnprocessableEntityHttpException('Invalid product analytics event payload.');
        }

        try {
            $this->analytics->record(
                $eventName,
                $request->getSession()->getId(),
                $user?->getUserId(),
                $properties,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
                $schemaVersion,
            );
        } catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), previous: $exception);
        }

        return new JsonResponse(['accepted' => true], Response::HTTP_ACCEPTED);
    }
}
