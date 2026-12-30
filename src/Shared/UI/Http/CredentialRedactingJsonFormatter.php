<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Redact temporary credentials from JSON log output, including nested exceptions
 * and objects that provide their own JSON serialization.
 */
final class CredentialRedactingJsonFormatter extends JsonFormatter
{
    private const TOKEN_PATH = '~(/(?:recuperar-contrasena|verificar-email|gl/recuperar-contrasinal|gl/verificar-correo)/)([^/?#\s"<>\\\\]+)~';
    private const TOKEN = '~^[a-f0-9]{64}$~D';
    private const REDACTED = '[redacted]';
    private const SAFE_FALLBACK = '{"message":"Sensitive HTTP log omitted because redaction failed","level_name":"ERROR"}';

    public function __construct(private readonly RequestStack $requestStack)
    {
        parent::__construct();
    }

    public function format(LogRecord $record): string
    {
        return $this->redactSerialized(parent::format($record), self::SAFE_FALLBACK . "\n");
    }

    /** @param LogRecord[] $records */
    public function formatBatch(array $records): string
    {
        $fallback = self::BATCH_MODE_JSON === $this->getBatchMode()
            ? '[' . self::SAFE_FALLBACK . ']'
            : self::SAFE_FALLBACK;

        return $this->redactSerialized(parent::formatBatch($records), $fallback);
    }

    private function redactSerialized(string $serialized, string $fallback): string
    {
        $credentials = [];
        if (false === preg_match_all(self::TOKEN_PATH, rawurldecode($serialized), $matches, PREG_SET_ORDER)) {
            return $fallback;
        }
        foreach ($matches as $match) {
            $token = rawurldecode($match[2]);
            if (1 === preg_match(self::TOKEN, $token)) {
                $credentials[] = $token;
            }
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null !== $request && 1 === preg_match(self::TOKEN_PATH, rawurldecode($request->getPathInfo()), $match)) {
            $token = $request->attributes->get('token');
            if (!is_string($token)) {
                $token = $match[2];
            }
            if (1 === preg_match(self::TOKEN, $token)) {
                $credentials[] = $token;
            }
            // Also handle a percent-encoded route prefix, including unmatched paths.
            $encodedPath = $request->getPathInfo();
            $serialized = str_replace($encodedPath, $match[1] . self::REDACTED, $serialized);
        }

        $serialized = preg_replace(self::TOKEN_PATH, '$1' . self::REDACTED, $serialized);
        if (null === $serialized) {
            return $fallback;
        }
        foreach (array_unique($credentials) as $credential) {
            // Match that exact credential, including mixed percent-encoded characters.
            // Every alternative consists only of safe ASCII hex or a percent escape.
            $pattern = '~' . implode('', array_map(
                static fn(string $char): string => '(?:' . $char . '|%' . strtoupper(dechex(ord($char))) . ')',
                str_split($credential),
            )) . '~i';
            $serialized = preg_replace($pattern, self::REDACTED, $serialized);
            if (null === $serialized) {
                return $fallback;
            }
        }

        return $serialized;
    }
}
