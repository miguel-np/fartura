<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use DateTimeImmutable;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class CredentialLogRedactionTest extends KernelTestCase
{
    /** @return iterable<string, array{string, string, string, 3?:bool}> */
    public static function sensitiveRoutes(): iterable
    {
        yield 'password GET' => ['/recuperar-contrasena/', 'GET', 'app_password_reset'];
        yield 'password POST' => ['/recuperar-contrasena/', 'POST', 'app_password_reset'];
        yield 'verification GET' => ['/verificar-email/', 'GET', 'app_email_verify'];
        yield 'Galician password' => ['/gl/recuperar-contrasinal/', 'GET', 'app_password_reset'];
        yield 'Galician verification' => ['/gl/verificar-correo/', 'GET', 'app_email_verify'];
        yield 'unmatched token URL' => ['/recuperar-contrasena/', 'GET', ''];
        yield 'encoded URL and credential' => ['/%72ecuperar-contrasena/', 'GET', 'app_password_reset', true];
    }

    public function testUnrelatedHexValueRemainsInNonSensitiveLogs(): void
    {
        self::bootKernel();
        $logger = self::getContainer()->get('monolog.logger.request');
        self::assertInstanceOf(Logger::class, $logger);
        $handler = $logger->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        $value = bin2hex(random_bytes(32));
        $record = new LogRecord(
            new DateTimeImmutable(),
            'request',
            Level::Info,
            'Unrelated diagnostic',
            ['route' => 'search_recipes', 'request_uri' => 'http://localhost/es/buscar?q=' . $value],
            ['request_id' => 'synthetic-request-id'],
        );
        $serialized = $handler->getFormatter()->format($record);
        self::assertIsString($serialized);
        self::assertStringContainsString($value, $serialized);
    }

    public function testBufferedLogCanRedactEncodedCredentialWithoutAnActiveRequest(): void
    {
        self::bootKernel();
        $logger = self::getContainer()->get('monolog.logger.request');
        self::assertInstanceOf(Logger::class, $logger);
        $handler = $logger->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        $token = bin2hex(random_bytes(32));
        $encoded = implode('', array_map(static fn(string $char): string => sprintf('%%%02X', ord($char)), str_split($token)));
        $record = new LogRecord(
            new DateTimeImmutable(),
            'request',
            Level::Info,
            'Buffered credential ' . $token,
            ['request_uri' => 'http://localhost/%72ecuperar-contrasena/' . $encoded],
            ['request_id' => 'synthetic-request-id'],
        );
        $serialized = $handler->getFormatter()->formatBatch([$record]);
        self::assertIsString($serialized);
        self::assertFalse(str_contains($serialized, $token));
        self::assertFalse(str_contains($serialized, $encoded));
        self::assertStringContainsString('synthetic-request-id', $serialized);
        self::assertIsArray(json_decode($serialized, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testAuditOutputAlsoRedactsCredentialsWithoutChangingEventName(): void
    {
        self::bootKernel();
        $logger = self::getContainer()->get('monolog.logger.audit');
        self::assertInstanceOf(Logger::class, $logger);
        $handler = $logger->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        $token = bin2hex(random_bytes(32));
        $record = new LogRecord(
            new DateTimeImmutable(),
            'audit',
            Level::Notice,
            'synthetic.audit.event',
            ['reference' => $token, 'url' => '/verificar-email/' . $token],
            ['request_id' => 'synthetic-request-id'],
        );
        $serialized = $handler->getFormatter()->format($record);
        self::assertIsString($serialized);
        self::assertFalse(str_contains($serialized, $token));
        $decoded = json_decode($serialized, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('synthetic.audit.event', $decoded['message']);
        self::assertSame('[redacted]', $decoded['context']['reference']);
    }

    public function testMalformedPathRedactionDoesNotReplaceShortTextGlobally(): void
    {
        self::bootKernel();
        $logger = self::getContainer()->get('monolog.logger.request');
        self::assertInstanceOf(Logger::class, $logger);
        $handler = $logger->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        $record = new LogRecord(
            new DateTimeImmutable(),
            'request',
            Level::Error,
            'a malformed link is invalid',
            ['request_uri' => '/verificar-email/a'],
        );
        $serialized = $handler->getFormatter()->format($record);
        self::assertIsString($serialized);
        $decoded = json_decode($serialized, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('a malformed link is invalid', $decoded['message']);
        self::assertSame('/verificar-email/[redacted]', $decoded['context']['request_uri']);
    }

    #[DataProvider('sensitiveRoutes')]
    public function testConfiguredRequestLoggerDoesNotSerializeTemporaryCredentials(string $prefix, string $method, string $route, bool $encoded = false): void
    {
        self::bootKernel();
        $logger = self::getContainer()->get('monolog.logger.request');
        self::assertInstanceOf(Logger::class, $logger);
        $handler = $logger->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        $stack = self::getContainer()->get(RequestStack::class);
        $token = bin2hex(random_bytes(32));
        $pathToken = $encoded ? implode('', array_map(static fn(string $char): string => sprintf('%%%02X', ord($char)), str_split($token))) : $token;
        $uri = 'http://localhost' . $prefix . $pathToken;
        $request = Request::create($uri, $method);
        if ('' !== $route) {
            $request->attributes->set('_route', $route);
            $request->attributes->set('token', $token);
        }
        $stack->push($request);

        try {
            $record = new LogRecord(
                new DateTimeImmutable(),
                'request',
                Level::Info,
                'Matched temporary credential route ' . $uri,
                [
                    'route' => $route,
                    'route_parameters' => ['_route' => $route, 'token' => $token],
                    'request_uri' => $uri,
                    'method' => $method,
                    'exception' => new \RuntimeException('Synthetic nested log ' . $token),
                    'serialized_context' => new class ($token) implements \JsonSerializable {
                        public function __construct(private readonly string $token) {}

                        /** @return array{value:string} */
                        public function jsonSerialize(): array
                        {
                            return ['value' => $this->token];
                        }
                    },
                ],
                ['request_id' => 'synthetic-request-id'],
            );
            $serialized = $handler->getFormatter()->format($record);
            self::assertIsString($serialized);
            self::assertFalse(str_contains($serialized, $token), 'A synthetic credential must never appear in JSON logs.');
            self::assertFalse(str_contains($serialized, $pathToken), 'An encoded credential must not appear in JSON logs.');
            $decoded = json_decode($serialized, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($route, $decoded['context']['route']);
            self::assertSame($method, $decoded['context']['method']);
            self::assertSame('synthetic-request-id', $decoded['extra']['request_id']);
        } finally {
            $stack->pop();
        }
    }
}
