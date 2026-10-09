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
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 1000],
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
        $message = $this->publicMessage($status);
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
                $violations[(string) $violation->getPropertyPath()][] = (string) $violation->getMessage();
            }
            if ([] !== $violations) {
                $details['fields'] = $violations;
            }
        }

        if ($this->containsInvalidJson($exception)) {
            $code = 'invalid_json';
            $message = 'Request body contains invalid JSON.';
        }

        if ($status >= 500) {
            $this->logger->error('Unhandled API exception.', [
                'exception_class' => $exception::class,
                'trace' => $this->safeTrace($exception),
                'route' => $request->attributes->get('_route'),
            ]);
        }

        $event->setResponse(ApiErrorResponse::create($status, $code, $message, $details, $responseHeaders));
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

    private function publicMessage(int $status): string
    {
        return match ($status) {
            400 => 'Request is invalid.',
            401 => 'Authentication is required.',
            403 => 'You are not allowed to perform this action.',
            404 => 'Resource not found.',
            405 => 'HTTP method is not allowed for this resource.',
            409 => 'Request conflicts with the current resource state.',
            410 => 'The requested resource is no longer available.',
            413 => 'Request payload is too large.',
            415 => 'Unsupported request content type.',
            422 => 'Request validation failed.',
            429 => 'Too many requests. Try again later.',
            default => $status >= 500
                ? 'An unexpected server error occurred.'
                : 'The request could not be completed.',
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
