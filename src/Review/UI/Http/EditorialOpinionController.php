<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\Port\RecipeOpinionSettings;
use App\Shared\Security\AccountActivityLock;
use App\Shared\Security\IdentifiableUserInterface;
use App\Shared\Security\RecipePublisherPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted(RecipePublisherPolicy::ATTRIBUTE)]
final class EditorialOpinionController extends AbstractController
{
    public function __construct(
        private readonly RecipeOpinionSettings $settings,
        private readonly AccountActivityLock $accounts,
    ) {}

    #[Route(path: ['es' => '/es/editor/recetas/{id}/opiniones', 'gl' => '/gl/editor/receitas/{id}/opinions'], name: 'editorial_recipe_opinions', methods: ['GET', 'POST'])]
    public function __invoke(string $id, Request $request, #[CurrentUser] IdentifiableUserInterface $user): Response
    {
        if (!Uuid::isValid($id)) {
            throw $this->createNotFoundException();
        }
        $owner = $user->getUserId();
        $enabled = $this->settings->ownedState($id, $owner);
        if (null === $enabled) {
            throw $this->createNotFoundException();
        }
        if (!$request->isMethod('POST')) {
            return $this->render('editorial/opinions.html.twig', ['recipe_id' => $id, 'enabled' => $enabled]);
        }
        if (!$this->isCsrfTokenValid('recipe_opinions_' . $id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $value = $request->request->getString('enabled');
        if (!in_array($value, ['0', '1'], true)) {
            return $this->render('editorial/opinions.html.twig', ['recipe_id' => $id, 'enabled' => $enabled, 'invalid' => true], new Response('', 422));
        }
        if (true !== $this->accounts->whileActive($owner, fn(): bool => $this->settings->setOwned($id, $owner, '1' === $value))) {
            throw $this->createNotFoundException();
        }
        $this->addFlash('success', '1' === $value ? 'editorial.opinions_enabled' : 'editorial.opinions_disabled');

        return $this->redirectToRoute('editorial_recipe_opinions', ['id' => $id], Response::HTTP_SEE_OTHER);
    }
}
