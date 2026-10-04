<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Notification;

use App\User\Application\Notification\Mailer;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class PhpMailMailer implements Mailer
{
    public function __construct(
        #[Autowire('%env(MAILER_FROM)%')]
        private readonly string $from,
    ) {}

    public function send(string $recipient, string $subject, string $body): void
    {
        $headers = [
            'From: ' . $this->from,
            'Content-Type: text/plain; charset=UTF-8',
            'X-Mailer: Fartura',
        ];

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

        if (!mail($recipient, $encodedSubject, $body, implode("\r\n", $headers))) {
            throw new RuntimeException('Unable to deliver the email.');
        }
    }
}
