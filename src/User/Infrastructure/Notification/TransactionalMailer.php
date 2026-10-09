<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Notification;

use App\User\Application\Notification\Mailer;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

final class TransactionalMailer implements Mailer
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(MAILER_MODE)%')]
        private readonly string $mode,
        #[Autowire('%env(MAILER_FROM)%')]
        private readonly string $from,
        #[Autowire('%env(MAILER_API_URL)%')]
        private readonly string $apiUrl,
        #[Autowire('%env(MAILER_API_KEY)%')]
        private readonly string $apiKey,
        #[Autowire('%kernel.secret%')]
        private readonly string $recipientHashKey,
    ) {}

    public function send(string $recipient, string $subject, string $body): void
    {
        $mode = strtolower(trim($this->mode));
        $recipientHash = hash_hmac('sha256', strtolower(trim($recipient)), $this->recipientHashKey);

        try {
            match ($mode) {
                'resend' => $this->sendViaResend($recipient, $subject, $body, $recipientHash),
                'php_mail' => $this->sendViaPhpMail($recipient, $subject, $body, $recipientHash),
                default => throw new RuntimeException(sprintf('Unsupported MAILER_MODE "%s".', $mode)),
            };
        } catch (Throwable $e) {
            $this->logger->error('Transactional email delivery failed.', [
                'transport' => $mode,
                'recipient_hash' => $recipientHash,
                'exception' => $e::class,
            ]);

            if ($e instanceof RuntimeException && str_starts_with($e->getMessage(), 'Unsupported MAILER_MODE')) {
                throw $e;
            }

            throw new RuntimeException('Unable to deliver the email.', 0, $e);
        }
    }

    private function sendViaResend(string $recipient, string $subject, string $body, string $recipientHash): void
    {
        if ('' === trim($this->apiUrl) || '' === trim($this->apiKey)) {
            throw new RuntimeException('MAILER_API_URL and MAILER_API_KEY are required for the resend transport.');
        }

        $response = $this->httpClient->request('POST', $this->apiUrl, [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'json' => [
                'from' => $this->from,
                'to' => [$recipient],
                'subject' => $subject,
                'text' => $body,
            ],
            'timeout' => 10,
        ]);

        $statusCode = $response->getStatusCode();
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new RuntimeException(sprintf('Transactional email provider returned HTTP %d.', $statusCode));
        }

        $providerId = null;
        $responseBody = $response->getContent(false);
        if ('' !== trim($responseBody)) {
            $responseData = json_decode($responseBody, true);
            $providerId = is_array($responseData) && isset($responseData['id']) && is_string($responseData['id'])
                ? $responseData['id']
                : null;
        }

        $this->logger->info('Transactional email accepted by provider.', [
            'transport' => 'resend',
            'recipient_hash' => $recipientHash,
            'provider_message_id' => $providerId,
        ]);
    }

    private function sendViaPhpMail(string $recipient, string $subject, string $body, string $recipientHash): void
    {
        $headers = [
            'From: ' . $this->from,
            'Content-Type: text/plain; charset=UTF-8',
            'X-Mailer: Fartura',
        ];

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

        if (!mail($recipient, $encodedSubject, $body, implode("\r\n", $headers))) {
            throw new RuntimeException('Local MTA rejected the message.');
        }

        $this->logger->info('Transactional email accepted by local mail transport.', [
            'transport' => 'php_mail',
            'recipient_hash' => $recipientHash,
        ]);
    }
}
