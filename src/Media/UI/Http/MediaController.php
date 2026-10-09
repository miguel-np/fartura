<?php

declare(strict_types=1);

namespace App\Media\UI\Http;

use App\Media\Application\ImageUploadService;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\UI\Http\ApiErrorResponse;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final readonly class MediaController
{
    public function __construct(private ImageUploadService $uploads) {}

    #[Route('/api/editor/media', name: 'editor_media_upload', methods: ['POST'])]
    public function upload(Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return ApiErrorResponse::create(422, 'validation_failed', 'A valid image file is required.');
        }

        $contents = file_get_contents($file->getPathname());
        if (false === $contents) {
            throw new \RuntimeException('Unable to read uploaded image.');
        }

        try {
            $asset = $this->uploads->store($contents, $user->getUserId());
        } catch (InvalidArgumentException $exception) {
            return ApiErrorResponse::create(422, 'validation_failed', 'The uploaded image is invalid or unsupported.');
        }

        return new JsonResponse([
            'id' => $asset->id(),
            'status' => $asset->status()->value,
            'original' => [
                'path' => $asset->originalPath(),
                'mimeType' => $asset->mimeType(),
                'width' => $asset->width(),
                'height' => $asset->height(),
                'bytes' => $asset->bytes(),
            ],
        ], 202);
    }
}
