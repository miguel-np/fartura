<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Media\Application\Port\MediaAssetRepository;
use App\Media\Application\Port\ObjectStorage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

#[AsMessageHandler]
final readonly class GenerateImageVariantsHandler
{
    public function __construct(
        private MediaAssetRepository $assets,
        private ObjectStorage $storage,
        private ImageVariantGenerator $generator,
    ) {}

    public function __invoke(GenerateImageVariantsMessage $message): void
    {
        $asset = $this->assets->get($message->assetId);
        if (null === $asset || 'ready' === $asset->status()->value) {
            return;
        }

        $asset->markProcessing();
        $this->assets->save($asset);

        try {
            $contents = $this->storage->get($asset->originalPath());
            $variants = $this->generator->generate($asset->id(), $contents);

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

            $asset->markReady($persistedVariants);
            $this->assets->save($asset);
        } catch (Throwable $exception) {
            $asset->markFailed($exception->getMessage());
            $this->assets->save($asset);
            throw $exception;
        }
    }
}
