<?php

declare(strict_types=1);

namespace App\Tests\Unit\User\Infrastructure\Notification;

use App\User\Infrastructure\Notification\TransactionalMailer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TransactionalMailerTest extends TestCase
{
    public function testResendTransportPostsMessageAndLogsProviderAcceptance(): void
    {
        $captured = [];

        $client = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$captured): MockResponse {
                $captured = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $options['headers'],
                    'body' => $options['body'],
                    'timeout' => $options['timeout'],
                ];

                return new MockResponse(
                    json_encode(['id' => 'email_123'], JSON_THROW_ON_ERROR),
                    ['http_code' => 200],
                );
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())
            ->method('info')
            ->with(
                'Transactional email accepted by provider.',
                self::callback(
                    static fn(array $context): bool
                    => 'resend' === $context['transport']
                    && 'email_123' === $context['provider_message_id']
                    && isset($context['recipient_hash'])
                    && 64 === strlen($context['recipient_hash']),
                ),
            );

        $mailer = new TransactionalMailer(
            $client,
            $logger,
            'resend',
            'Fartura <no-reply@example.com>',
            'https://api.resend.com/emails',
            'test-api-key',
            'test-app-secret',
        );

        $mailer->send('User@example.com', 'Verifica tu correo', 'Contenido del mensaje.');

        self::assertSame('POST', $captured['method']);
        self::assertSame('https://api.resend.com/emails', $captured['url']);
        self::assertSame(
            [
                'from' => 'Fartura <no-reply@example.com>',
                'to' => ['User@example.com'],
                'subject' => 'Verifica tu correo',
                'text' => 'Contenido del mensaje.',
            ],
            json_decode($captured['body'], true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame(10.0, $captured['timeout']);
    }

    public function testProviderFailureIsLoggedWithoutRecipientAddress(): void
    {
        $client = new MockHttpClient(
            new MockResponse('provider failure', ['http_code' => 503]),
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())
            ->method('error')
            ->with(
                'Transactional email delivery failed.',
                self::callback(
                    static fn(array $context): bool
                    => 'resend' === $context['transport']
                    && isset($context['recipient_hash'])
                    && 64 === strlen($context['recipient_hash'])
                    && !str_contains((string) json_encode($context), 'User@example.com'),
                ),
            );

        $mailer = new TransactionalMailer(
            $client,
            $logger,
            'resend',
            'no-reply@example.com',
            'https://api.resend.com/emails',
            'test-api-key',
            'test-app-secret',
        );

        $this->expectExceptionObject(new \RuntimeException('Unable to deliver the email.'));

        $mailer->send('User@example.com', 'Asunto', 'Cuerpo');
    }

    public function testMissingApiCredentialsFailFast(): void
    {
        $mailer = new TransactionalMailer(
            new MockHttpClient(),
            $this->createMock(LoggerInterface::class),
            'resend',
            'no-reply@example.com',
            '',
            '',
            'test-app-secret',
        );

        $this->expectExceptionObject(new \RuntimeException('Unable to deliver the email.'));

        $mailer->send('user@example.com', 'Asunto', 'Cuerpo');
    }

    public function testUnsupportedTransportIsRejected(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Transactional email delivery failed.',
            self::callback(static fn (array $context): bool => isset($context['recipient_hash'], $context['exception']) && !isset($context['message'])),
        );

        $mailer = new TransactionalMailer(
            new MockHttpClient(),
            $logger,
            'smtp',
            'no-reply@example.com',
            '',
            '',
            'test-app-secret',
        );

        $this->expectExceptionObject(new \RuntimeException('Unsupported MAILER_MODE "smtp".'));

        $mailer->send('user@example.com', 'Asunto', 'Cuerpo');
    }
}
