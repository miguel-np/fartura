<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Session tokens for the legacy editorial media API, distinct from SSR form tokens. */
final readonly class EditorialMediaCsrf
{
    public const string UPLOAD = 'editor_media_upload';
    public const string COVER = 'editor_recipe_cover_media';

    public function __construct(private CsrfTokenManagerInterface $tokens) {}

    /** @return array{upload: string, cover: string} */
    public function issue(): array
    {
        return [
            'upload' => $this->tokens->getToken(self::UPLOAD)->getValue(),
            'cover' => $this->tokens->getToken(self::COVER)->getValue(),
        ];
    }

    public function requireValid(Request $request, string $action): void
    {
        $value = trim((string) $request->headers->get('X-CSRF-TOKEN', ''));
        if ('' === $value || !$this->tokens->isTokenValid(new CsrfToken($action, $value))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }
}
