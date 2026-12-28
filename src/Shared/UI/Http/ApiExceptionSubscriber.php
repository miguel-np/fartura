<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ApiErrorLocalizer $apiErrorLocalizer,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            // Let the security firewall handle authentication failures before formatting other API errors.
            KernelEvents::EXCEPTION => ['onKernelException', 0],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();

        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        $exception = $event->getThrowable();
        $status = $this->statusCode($exception);
        $code = $this->errorCode($status);
        $message = $this->apiErrorLocalizer->translate($request, $this->publicMessageKey($status));
        /** @var array{fields?: array<string, list<string>>, retryAfter?: string} $details */
        $details = [];
        $responseHeaders = [];

        if ($exception instanceof HttpExceptionInterface) {
            $retryAfter = $exception->getHeaders()['Retry-After'] ?? null;
            if (null !== $retryAfter) {
                $retryAfter = (string) $retryAfter;
                $details['retryAfter'] = $retryAfter;
                $responseHeaders['Retry-After'] = $retryAfter;
            }
        }

        $validationFailure = $exception instanceof ValidationFailedException
            ? $exception
            : ($exception->getPrevious() instanceof ValidationFailedException ? $exception->getPrevious() : null);

        if (null !== $validationFailure) {
            $violations = [];
            foreach ($validationFailure->getViolations() as $violation) {
                $violations[(string) $violation->getPropertyPath()][] = $this->apiErrorLocalizer->translateValidator(
                    $request,
                    (string) $violation->getMessageTemplate(),
                    $violation->getParameters(),
                );
            }
            if ([] !== $violations) {
                $details['fields'] = $violations;
            }
        }

        if ($this->containsInvalidJson($exception)) {
            $code = 'invalid_json';
            $message = $this->apiErrorLocalizer->translate($request, 'api_error.invalid_json');
        }

        if ($status >= 500) {
            $this->logger->error('Unhandled API exception.', [
                'exception_class' => $exception::class,
                'trace' => $this->safeTrace($exception),
                'route' => $request->attributes->get('_route'),
            ]);
        }

        $event->setResponse($this->apiErrorLocalizer->localize(ApiErrorResponse::create($status, $code, $message, $details, $responseHeaders), $request));
    }

    private function statusCode(\Throwable $exception): int
    {
        if ($exception instanceof HttpExceptionInterface) {
            return $exception->getStatusCode();
        }

        if ($exception instanceof AuthenticationException) {
            return Response::HTTP_UNAUTHORIZED;
        }

        if ($exception instanceof AccessDeniedException) {
            return Response::HTTP_FORBIDDEN;
        }

        if ($exception instanceof ValidationFailedException) {
            return Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return Response::HTTP_INTERNAL_SERVER_ERROR;
    }

    private function errorCode(int $status): string
    {
        return match ($status) {
            400 => 'bad_request',
            401 => 'authentication_required',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            409 => 'conflict',
            410 => 'resource_gone',
            413 => 'payload_too_large',
            415 => 'unsupported_media_type',
            422 => 'validation_failed',
            429 => 'rate_limited',
            default => $status >= 500 ? 'internal_error' : 'request_failed',
        };
    }

    private function publicMessageKey(int $status): string
    {
        return match ($status) {
            400 => 'api_error.bad_request',
            401 => 'api_error.authentication_required',
            403 => 'api_error.forbidden',
            404 => 'api_error.not_found',
            405 => 'api_error.method_not_allowed',
            409 => 'api_error.conflict',
            410 => 'api_error.resource_gone',
            413 => 'api_error.payload_too_large',
            415 => 'api_error.unsupported_media_type',
            422 => 'api_error.validation_failed',
            429 => 'api_error.rate_limited',
            default => $status >= 500 ? 'api_error.internal_error' : 'api_error.request_failed',
        };
    }

    /**
     * Keep diagnostic frames useful without logging exception arguments, which may contain request data.
     *
     * @return list<array<string, mixed>>
     */
    private function safeTrace(\Throwable $exception): array
    {
        $frames = [];
        foreach (array_slice($exception->getTrace(), 0, 20) as $frame) {
            $frames[] = array_intersect_key($frame, array_flip(['file', 'line', 'class', 'type', 'function']));
        }

        return $frames;
    }

    private function containsInvalidJson(\Throwable $exception): bool
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof NotEncodableValueException) {
                return true;
            }
        }

        return false;
    }
}
