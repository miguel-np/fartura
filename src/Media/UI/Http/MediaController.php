<?php

declare(strict_types=1);

namespace App\Media\UI\Http;

use App\Media\Application\ImageUploadService;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\RecipePublisherPolicy;
use App\Shared\UI\Http\ApiErrorLocalizer;
use App\Shared\UI\Http\ApiErrorResponse;
use App\Shared\UI\Http\EditorialMediaCsrf;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(RecipePublisherPolicy::ATTRIBUTE)]
final readonly class MediaController
{
    public function __construct(
        private ImageUploadService $uploads,
        private ApiErrorLocalizer $apiErrorLocalizer,
        private EditorialMediaCsrf $csrf,
    ) {}

    #[Route('/api/editor/media/csrf', name: 'editor_media_csrf', methods: ['GET'])]
    public function csrfTokens(): JsonResponse
    {
        return new JsonResponse($this->csrf->issue(), 200, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/api/editor/media', name: 'editor_media_upload', methods: ['POST'])]
    public function upload(Request $request, #[CurrentUser] IdentifiableUserInterface $user): JsonResponse
    {
        $this->csrf->requireValid($request, EditorialMediaCsrf::UPLOAD);

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(422, 'validation_failed', $this->apiErrorLocalizer->translate($request, 'api_error.image_required')), $request);
        }

        $contents = file_get_contents($file->getPathname());
        if (false === $contents) {
            throw new \RuntimeException('Unable to read uploaded image.');
        }

        try {
            $asset = $this->uploads->store($contents, $user->getUserId());
        } catch (InvalidArgumentException $exception) {
            return $this->apiErrorLocalizer->localize(ApiErrorResponse::create(422, 'validation_failed', $this->apiErrorLocalizer->translate($request, 'api_error.image_invalid')), $request);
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
