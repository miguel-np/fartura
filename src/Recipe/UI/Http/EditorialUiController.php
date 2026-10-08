<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http;

use App\Recipe\Application\Query\EditorialRecipeListQuery;
use App\Recipe\Application\RecipeLocalizationFactory;
use App\Recipe\Application\RecipeVersionFactory;
use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;
use App\Recipe\Domain\Model\RecipeStatus;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Shared\Security\PublicProfileUserInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_EDITOR')]
final class EditorialUiController extends AbstractController
{
    public function __construct(
        private readonly RecipeRepository $recipes,
        private readonly RecipeLocalizationRepository $localizations,
        private readonly RecipeVersionFactory $versionFactory,
        private readonly RecipeLocalizationFactory $localizationFactory,
        private readonly EditorialRecipeListQuery $editorialRecipeList,
    ) {}

    #[Route(path: ['es' => '/es/editor/recetas', 'gl' => '/gl/editor/receitas'], name: 'editorial_recipe_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] PublicProfileUserInterface $user): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $status = (string) $request->query->get('status', '');
        $allowedStatuses = array_map(static fn (RecipeStatus $value): string => $value->value, RecipeStatus::cases());

        if (!in_array($status, $allowedStatuses, true)) {
            $status = '';
        }

        $allRecipes = $this->editorialRecipeList->findByAuthor($user->getUserId());
        $recipes = array_values(array_filter($allRecipes, static function ($recipe) use ($query, $status): bool {
            if ('' !== $status && $recipe->latest_status?->value !== $status) {
                return false;
            }

            if ('' === $query) {
                return true;
            }

            $haystack = mb_strtolower($recipe->title . ' ' . $recipe->slug);
            return str_contains($haystack, mb_strtolower($query));
        }));

        return $this->render('editorial/list.html.twig', [
            'recipes' => $recipes,
            'total_recipes' => count($allRecipes),
            'query' => $query,
            'status' => $status,
        ]);
    }
