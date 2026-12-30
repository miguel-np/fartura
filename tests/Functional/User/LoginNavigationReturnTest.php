<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeIngredient;
use App\Recipe\Domain\Model\RecipeStep;
use App\Recipe\Domain\Model\RecipeVersion;
use App\Recipe\Domain\Model\Slug;
use App\Recipe\Domain\Repository\RecipeRepository;
use App\Tests\Support\FunctionalWebTestCase;
use App\User\Application\Security\TotpService;
use App\User\Application\Security\TwoFactorSecretCipher;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

final class LoginNavigationReturnTest extends FunctionalWebTestCase
{
    /** @return iterable<array{string,string,string}> */
    public static function destinations(): iterable
    {
        yield 'ES favorites' => ['/es', 'Favoritos', '/es/favoritos'];
        yield 'ES collections' => ['/es', 'Colecciones', '/es/colecciones'];
        yield 'ES profile' => ['/es', 'Perfil', '/es/perfil'];
        yield 'GL favorites' => ['/gl', 'Favoritos', '/gl/favoritos'];
        yield 'GL collections' => ['/gl', 'Coleccións', '/gl/coleccions'];
        yield 'GL profile' => ['/gl', 'Perfil', '/gl/perfil'];
    }

    #[DataProvider('destinations')]
    public function testGuestReturnsToSelectedPersonalDestination(string $home, string $label, string $destination): void
    {
        $client = static::createClient();
        $reader = $this->verifiedUser();
        $crawler = $client->request('GET', $home);
        $link = $crawler->filter('nav.mobile-nav')->selectLink($label)->link();
        $client->click($link);
        if ($client->getResponse()->isRedirect()) {
            $client->followRedirect();
        }
        self::assertSelectorExists('form.auth-form');
        $this->submitLogin($client, $reader);
        self::assertSame($destination, parse_url((string) $client->getResponse()->headers->get('Location'), PHP_URL_PATH));
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="' . substr($home, 1) . '"]');
    }

    public function testDirectGalicianLoginKeepsLanguage(): void
    {
        $client = static::createClient();
        $reader = $this->verifiedUser();
        $client->request('GET', '/gl/entrar');
        $this->submitLogin($client, $reader);
        self::assertMatchesRegularExpression('~^/gl/?$~', (string) parse_url((string) $client->getResponse()->headers->get('Location'), PHP_URL_PATH));
    }

    public function testReviewLoginReturnsToTheRecipeInsteadOfHome(): void
    {
        $client = static::createClient();
        $author = $this->verifiedUser();
        $reader = $this->verifiedUser();
        $recipeId = RecipeId::fromString(Uuid::v7()->toRfc4122());
        $slug = 'return-' . bin2hex(random_bytes(5));
        $draft = RecipeVersion::draft(1, 'Return fixture');
        $draft->addIngredient(new RecipeIngredient('patata', '1', 'ud', null, 1, false));
        $draft->addStep(new RecipeStep(1, 'Cocer.'));
        $recipe = Recipe::create($recipeId, Slug::fromString($slug), $author->id(), $draft);
        $repository = static::getContainer()->get(RecipeRepository::class);
        $recipe->publishVersion(1);
        $repository->publish($recipe, 1, 'es');
        $path = '/es/recetas/' . $slug;
        $crawler = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $link = $crawler->filter('#community-reviews')->filter('a[href*="acceder"]')->last()->link();
        $client->click($link);
        self::assertSelectorExists('form.auth-form');
        $this->submitLogin($client, $reader);
        self::assertSame($path, parse_url((string) $client->getResponse()->headers->get('Location'), PHP_URL_PATH));
        self::assertSame('community-reviews', parse_url((string) $client->getResponse()->headers->get('Location'), PHP_URL_FRAGMENT));
    }

    public function testUnsafeExplicitReturnStillFallsBackToLocalHome(): void
    {
        $client = static::createClient();
        $reader = $this->verifiedUser();
        $client->request('GET', '/es/acceder?return=' . rawurlencode('//external.invalid/path'));
        $this->submitLogin($client, $reader);
        self::assertMatchesRegularExpression('~^/es/?$~', (string) parse_url((string) $client->getResponse()->headers->get('Location'), PHP_URL_PATH));
        self::assertNotSame('external.invalid', parse_url((string) $client->getResponse()->headers->get('Location'), PHP_URL_HOST));
    }

    public function testSecondFactorKeepsPersonalDestinationAfterInvalidCode(): void
    {
        $client = static::createClient();
        $reader = $this->verifiedUser();
        $totp = static::getContainer()->get(TotpService::class);
        $cipher = static::getContainer()->get(TwoFactorSecretCipher::class);
        $reader->enableTwoFactor($cipher->encrypt($totp->generateSecret()), [password_hash('AAAAA-BBBBB', PASSWORD_DEFAULT)]);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->request('GET', '/gl/favoritos');
        $client->followRedirect();
        $this->submitLogin($client, $reader);
        $crawler = $client->followRedirect();
        self::assertSelectorExists('form.auth-form');
        $client->submit($crawler->filter('form.auth-form')->form(['code' => 'WRONG-CODE']));
        self::assertResponseStatusCodeSame(422);
        $client->submit($client->getCrawler()->filter('form.auth-form')->form(['code' => 'AAAAA-BBBBB']));
        self::assertResponseRedirects('/gl/favoritos');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function verifiedUser(): UserRecord
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new UserRecord(Uuid::v7()->toRfc4122(), 'return-' . bin2hex(random_bytes(6)) . '@example.test', password_hash('correct-password', PASSWORD_BCRYPT));
        $user->verifyEmail();
        $user->changePublicDisplayName('Return fixture');
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function submitLogin(KernelBrowser $client, UserRecord $user): void
    {
        $form = $client->getCrawler()->filter('form.auth-form')->form();
        $client->submit($form, ['_username' => $user->email(), '_password' => 'correct-password']);
        self::assertResponseRedirects();
    }
}
