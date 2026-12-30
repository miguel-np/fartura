<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Media\Domain\Model\MediaAsset;
use App\Shared\Security\AccountActivityLock;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

final readonly class ImageUploadService
{
    public function __construct(
        private ObjectStorage $storage,
        private MediaAssetRepository $assets,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private AccountActivityLock $accounts,
    ) {}

    public function store(string $contents, string $uploaderId): MediaAsset
    {
        $image = ImageInputPolicy::inspect($contents);
        $mime = $image['mimeType'];

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new InvalidArgumentException('Unsupported image type.'),
        };
        $assetId = Uuid::v7()->toRfc4122();
        $path = sprintf('recipes/original/%s.%s', $assetId, $extension);

        $asset = MediaAsset::pending(
            $assetId,
            $uploaderId,
            $path,
            $mime,
            $image['width'],
            $image['height'],
            strlen($contents),
        );

        $writeAttempted = false;
        try {
            $persisted = $this->accounts->whileActive($uploaderId, function () use ($asset, $path, $contents, $mime, &$writeAttempted): MediaAsset {
                $writeAttempted = true;
                $this->storage->putPrivate($path, $contents, $mime);
                $this->assets->save($asset);

                return $asset;
            });
            if (null === $persisted) {
                throw new InvalidArgumentException('Account is unavailable.');
            }
        } catch (Throwable $exception) {
            if ($writeAttempted) {
                try {
                    // A failed upload or database transaction must not leave an unreferenced original.
                    $this->storage->delete($path);
                } catch (Throwable $cleanupException) {
                    $this->logger->critical('An original media object could not be cleaned up after upload persistence failed.', [
                        'asset_id' => $assetId,
                        'object_path' => $path,
                        'exception_class' => $cleanupException::class,
                    ]);
                }
            }

            throw $exception;
        }

        try {
            $this->bus->dispatch(new GenerateImageVariantsMessage($assetId));
        } catch (Throwable $exception) {
            // Keep the persisted asset pending: media:recover-pending can safely requeue it.
            $this->logger->error('Media processing dispatch failed; the pending asset is eligible for recovery.', [
                'asset_id' => $assetId,
                'exception_class' => $exception::class,
            ]);
        }

        return $asset;
    }
}
