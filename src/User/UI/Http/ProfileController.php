<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Application\PersonalSpaceService;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class ProfileController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PersonalSpaceService $personalSpace,
    ) {}

    #[Route(path: ['es' => '/es/perfil', 'gl' => '/gl/perfil'], name: 'profile_edit', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, #[CurrentUser] UserRecord $user): Response
    {
        $error = null;
        $displayName = $user->publicDisplayName() ?? '';

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('profile', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            $displayName = trim((string) $request->request->get('public_name'));
            if ('' === $displayName || mb_strlen($displayName) > 80) {
                $error = 'profile.display_name_required';
            } else {
                $user->changePublicDisplayName($displayName);
                $this->entityManager->flush();
                $this->addFlash('success', 'profile.saved');

                return $this->redirectToRoute('profile_edit', [], 303);
            }
        }

        return $this->render('profile/edit.html.twig', [
            'public_name' => $displayName,
            'error' => $error,
            'summary' => $this->personalSpace->summary($user->getUserIdentifier()),
        ], new Response('', null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
