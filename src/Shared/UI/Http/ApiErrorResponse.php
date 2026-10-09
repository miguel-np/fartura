<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\HttpFoundation\JsonResponse;

final class ApiErrorResponse
{
    /**
     * @param array{fields?: array<string, list<string>>, retryAfter?: string} $details
     * @param array<string, string> $headers
     */
    public static function create(
        int $status,
        string $code,
        string $message,
        array $details = [],
        array $headers = [],
    ): JsonResponse {
        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if (isset($details['fields'])) {
            $error['fields'] = $details['fields'];
        }

        if (isset($details['retryAfter'])) {
            $error['retryAfter'] = $details['retryAfter'];
        }

        return new JsonResponse(['error' => $error], $status, $headers);
    }
}
