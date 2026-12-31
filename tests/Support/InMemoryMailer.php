<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\User\Application\Notification\Mailer;

final class InMemoryMailer implements Mailer
{
    /** @var list<array{recipient:string,subject:string,body:string}> */
    private static array $messages = [];

    private static bool $failOnSend = false;

    public function __construct(private readonly ?string $mailboxDirectory = null) {}

    public function send(string $recipient, string $subject, string $body): void
    {
        if (self::$failOnSend) {
            throw new \RuntimeException('Simulated transactional email failure.');
        }

        $message = [
            'recipient' => $recipient,
            'subject' => $subject,
            'body' => $body,
        ];

        if (null !== $this->mailboxDirectory && '' !== $this->mailboxDirectory) {
            $this->capture($message);
        }
        self::$messages[] = $message;
    }

    /** @param array{recipient:string,subject:string,body:string} $message */
    private function capture(array $message): void
    {
        $recipient = strtolower($message['recipient']);
        $directory = $this->mailboxDirectory;
        if (null === $directory || !is_dir($directory) || is_link($directory)
            || (fileperms($directory) & 0077) !== 0
            || false === filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || !str_ends_with($recipient, '@example.test')) {
            throw new \RuntimeException('Synthetic mailbox requires a private directory and a fixture recipient.');
        }

        $temporary = tempnam($directory, 'message-');
        if (false === $temporary) {
            throw new \RuntimeException('Unable to capture synthetic email.');
        }
        try {
            if (!chmod($temporary, 0600)
                || false === file_put_contents($temporary, json_encode($message, JSON_THROW_ON_ERROR))
                || !rename($temporary, $directory . '/' . hash('sha256', $recipient) . '.json')) {
                throw new \RuntimeException('Unable to capture synthetic email.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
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
