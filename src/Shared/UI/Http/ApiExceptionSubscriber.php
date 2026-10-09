<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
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
        $payload = [
            'error' => [
                'code' => $this->errorCode($status),
                'message' => $this->publicMessage($exception, $status),
            ],
        ];

        $responseHeaders = [];
        if ($exception instanceof HttpExceptionInterface && $exception->getHeaders() !== []) {
            $retryAfter = $exception->getHeaders()['Retry-After'] ?? null;
            if (null !== $retryAfter) {
                $payload['error']['retryAfter'] = (string) $retryAfter;
                $responseHeaders['Retry-After'] = (string) $retryAfter;
            }
        }

        if ($exception->getPrevious() instanceof ValidationFailedException) {
            $violations = [];
            foreach ($exception->getPrevious()->getViolations() as $violation) {
                $violations[(string) $violation->getPropertyPath()][] = (string) $violation->getMessage();
            }
            $payload['error']['fields'] = $violations;
        }

        if ($exception->getPrevious() instanceof NotEncodableValueException) {
            $payload['error']['code'] = 'invalid_json';
            $payload['error']['message'] = 'Request body contains invalid JSON.';
        }

        if ($status >= 500) {
            $this->logger->error('Unhandled API exception.', [
                'exception_class' => $exception::class,
                'trace' => $this->safeTrace($exception),
                'route' => $request->attributes->get('_route'),
            ]);
        }

        $event->setResponse(new JsonResponse($payload, $status, $responseHeaders));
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
            409 => 'conflict',
            422 => 'validation_failed',
            429 => 'rate_limited',
            default => $status >= 500 ? 'internal_error' : 'request_failed',
        };
    }

    private function publicMessage(\Throwable $exception, int $status): string
    {
        if ($status >= 500) {
            return 'An unexpected server error occurred.';
        }

        if ($exception instanceof ValidationFailedException) {
            return 'Request validation failed.';
        }

        if ($exception instanceof HttpExceptionInterface && $status >= 400) {
            $message = trim($exception->getMessage());
            if ('' !== $message) {
                return $message;
            }
        }

        return match ($status) {
            401 => 'Authentication is required.',
            403 => 'You are not allowed to perform this action.',
            404 => 'Resource not found.',
            409 => 'Request conflicts with the current resource state.',
            422 => 'Request validation failed.',
            429 => 'Too many requests. Try again later.',
            default => 'Invalid request.',
        };
    }
}
