<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Localizes API error messages while keeping machine-readable error codes stable.
 * The API defaults to Spanish unless the caller explicitly negotiates a supported locale.
 */
final readonly class ApiErrorLocalizer
{
    public function __construct(private TranslatorInterface $translator) {}

    public function locale(Request $request): string
    {
        if (!$request->headers->has('Accept-Language')) {
            return 'es';
        }

        return $request->getPreferredLanguage(['es', 'gl']) ?? 'es';
    }

    public function translate(Request $request, string $key): string
    {
        return $this->translator->trans($key, [], 'messages', $this->locale($request));
    }

    /**
     * Translate Symfony Validator messages using the same negotiated locale as the API envelope.
     *
     * @param array<string, mixed> $parameters
     */
    public function translateValidator(Request $request, string $message, array $parameters = []): string
    {
        return $this->translator->trans($message, $parameters, 'validators', $this->locale($request));
    }

    public function localize(JsonResponse $response, Request $request): JsonResponse
    {
        $response->headers->set('Content-Language', $this->locale($request));
        $response->setVary('Accept-Language', false);

        return $response;
    }
}
