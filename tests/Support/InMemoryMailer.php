<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\User\Application\Notification\Mailer;

/** Test double for email delivery. Keeps state across client requests in functional tests. */
final class InMemoryMailer implements Mailer
{
    /** @var list<array{recipient:string,subject:string,body:string}> */
    /** @var list<array{recipient:string,subject:string,body:string}> */
    private static array $messages = [];

    public function send(string $recipient, string $subject, string $body): void
    {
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
        if ([] === $this->messages) {
            throw new \LogicException('No email was sent.');
        }

        return self::$messages[array_key_last(self::$messages)];
    }

    public function reset(): void
    {
        self::$messages = [];
    }
}
