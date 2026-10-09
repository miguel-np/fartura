<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Monolog\LogRecord;
use Symfony\Component\HttpFoundation\RequestStack;

final class RequestIdProcessor
{
    public function __construct(
        private readonly RequestStack $requestStack,
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $requestId = $this->requestStack->getCurrentRequest()?->attributes->get('_request_id');

        if (!is_string($requestId) || '' === $requestId) {
            return $record;
        }

        return $record->with(extra: $record->extra + ['request_id' => $requestId]);
    }
}
