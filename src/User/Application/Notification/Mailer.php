<?php

declare(strict_types=1);

namespace App\User\Application\Notification;

interface Mailer
{
    public function send(string $recipient, string $subject, string $body): void;
}
