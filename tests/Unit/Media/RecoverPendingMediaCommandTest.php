<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\GenerateImageVariantsMessage;
use App\Media\Application\Port\MediaAssetRepository;
use App\Media\UI\Command\RecoverPendingMediaCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RecoverPendingMediaCommandTest extends TestCase
{
    public function testClaimsAndDispatchesStalePendingAssets(): void
    {
        $assets = $this->createMock(MediaAssetRepository::class);
        $assets->expects(self::once())
            ->method('claimStalePendingIds')
            ->with(self::isInstanceOf(\DateTimeImmutable::class), 25)
            ->willReturn([
                'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa',
                'bbbbbbbb-bbbb-7bbb-8bbb-bbbbbbbbbbbb',
            ]);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))
            ->method('dispatch')
            ->with(self::isInstanceOf(GenerateImageVariantsMessage::class))
            ->willReturnCallback(static fn(object $message): Envelope => new Envelope($message));

        $tester = new CommandTester(new RecoverPendingMediaCommand($assets, $bus));
        $status = $tester->execute(['--older-than' => 30, '--limit' => 25]);

        self::assertSame(0, $status);
        self::assertStringContainsString('Reencoladas 2 cargas pendientes de 2 reclamadas.', $tester->getDisplay());
    }

    public function testRejectsUnsafeRecoveryBounds(): void
    {
        $assets = $this->createMock(MediaAssetRepository::class);
        $assets->expects(self::never())->method('claimStalePendingIds');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $tester = new CommandTester(new RecoverPendingMediaCommand($assets, $bus));
        $status = $tester->execute(['--older-than' => 0, '--limit' => 25]);

        self::assertSame(2, $status);
    }
}
