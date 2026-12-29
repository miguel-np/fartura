<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use App\Shared\Security\AccountActivityLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

#[AsMessageHandler]
final readonly class GenerateImageVariantsHandler
{
    public function __construct(
        private MediaAssetRepository $assets,
        private ObjectStorage $storage,
        private ImageVariantGenerator $generator,
        private AccountActivityLock $accounts,
    ) {}

    public function __invoke(GenerateImageVariantsMessage $message): void
    {
        $asset = $this->assets->get($message->assetId);
        if (null === $asset || 'ready' === $asset->status()->value) {
            return;
        }

        $failure = $this->accounts->whileActive($asset->uploaderId(), function () use ($message): ?Throwable {
            $current = $this->assets->get($message->assetId);
            if (null === $current || 'ready' === $current->status()->value) {
                return null;
            }
            $current->markProcessing();
            $this->assets->save($current);

            try {
                $contents = $this->storage->get($current->originalPath());
                $variants = $this->generator->generate($current->id(), $contents);

                $persistedVariants = [];
                foreach ($variants as $name => $variant) {
                    $this->storage->putPrivate(
                        $variant['path'],
                        $variant['contents'],
                        $variant['mimeType'],
                    );
                    unset($variant['contents']);
                    $persistedVariants[$name] = $variant;
                }

                $current->markReady($persistedVariants);
                $this->assets->save($current);

                return null;
            } catch (Throwable $exception) {
                $current->markFailed($exception->getMessage());
                $this->assets->save($current);

                // Commit the failed state before Messenger retries the delivery.
                return $exception;
            }
        });
        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }
}
