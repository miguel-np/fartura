<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\User\Application\Notification\Mailer;

final class InMemoryMailer implements Mailer
{
    /** @var list<array{recipient:string,subject:string,body:string}> */
    private array $messages = [];

    public function send(string $recipient, string $subject, string $body): void
    {
        $this->messages[] = [
            'recipient' => $recipient,
            'subject' => $subject,
            'body' => $body,
        ];
    }

    /** @return list<array{recipient:string,subject:string,body:string}> */
    public function messages(): array
    {
        return $this->messages;
    }

    public function lastMessage(): array
    {
        if ([] === $this->messages) {
            throw new \LogicException('No email was sent.');
        }

        return $this->messages[array_key_last($this->messages)];
    }

    public function reset(): void
    {
        $this->messages = [];
    }
}
