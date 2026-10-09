<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class ApiAuthenticationEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ApiErrorLocalizer $apiErrorLocalizer,
    ) {}

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (str_starts_with($request->getPathInfo(), '/api/')) {
            return $this->apiErrorLocalizer->localize(
                ApiErrorResponse::create(
                    Response::HTTP_UNAUTHORIZED,
                    'authentication_required',
                    $this->apiErrorLocalizer->translate($request, 'api_error.authentication_required'),
                ),
                $request,
            );
        }

        return new RedirectResponse($this->urlGenerator->generate('app_login'));
    }
}
