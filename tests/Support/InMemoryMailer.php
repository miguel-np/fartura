<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\User\Application\Notification\Mailer;

final class InMemoryMailer implements Mailer
{
    /** @var list<array{recipient:string,subject:string,body:string}> */
    private static array $messages = [];

    private static bool $failOnSend = false;

    public function send(string $recipient, string $subject, string $body): void
    {
        if (self::$failOnSend) {
            throw new \RuntimeException('Simulated transactional email failure.');
        }

        self::$messages[] = [
            'recipient' => $recipient,
            'subject' => $subject,
            'body' => $body,
        ];
    }

    /** @return list<array{recipient:string,subject:string,body:string}> */
    public function messages(): array
    {
        return self::$messages;
    }

    public function lastMessage(): array
    {
        if ([] === self::$messages) {
            throw new \LogicException('No email was sent.');
        }

        return self::$messages[array_key_last(self::$messages)];
    }

    public function failOnSend(bool $fail): void
    {
        self::$failOnSend = $fail;
    }

    public function reset(): void
    {
        self::$messages = [];
        self::$failOnSend = false;
    }
}
