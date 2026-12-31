<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Tests\Support\InMemoryMailer;
use PHPUnit\Framework\TestCase;

final class InMemoryMailerMailboxTest extends TestCase
{
    public function testSyntheticMailboxCapturesLatestMessagePrivately(): void
    {
        $directory = sys_get_temp_dir() . '/fartura-mailbox-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($directory, 0700));
        $recipient = 'mailbox-probe@example.test';
        $path = $directory . '/' . hash('sha256', $recipient) . '.json';
        $mailer = null;
        try {
            $mailer = new InMemoryMailer($directory);
            $mailer->reset();
            $mailer->send($recipient, 'Synthetic first message', 'Synthetic first body');
            $mailer->send($recipient, 'Synthetic second message', 'Synthetic second body');
            self::assertFileExists($path);
            self::assertSame(0600, fileperms($path) & 0777);
            self::assertSame(['recipient' => $recipient, 'subject' => 'Synthetic second message', 'body' => 'Synthetic second body'], json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
            self::assertCount(2, $mailer->messages());
        } finally {
            $mailer?->reset();
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function testMailboxRejectsNonFixtureRecipient(): void
    {
        $directory = sys_get_temp_dir() . '/fartura-mailbox-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($directory, 0700));
        $mailer = null;
        try {
            $mailer = new InMemoryMailer($directory);
            $this->expectException(\RuntimeException::class);
            $mailer->send('not-a-fixture@example.invalid', 'Synthetic subject', 'Synthetic body');
        } finally {
            $mailer?->reset();
            self::assertSame([], glob($directory . '/*'));
            rmdir($directory);
        }
    }
}
