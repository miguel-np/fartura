<?php

declare(strict_types=1);

namespace App\Tests\Functional\User;

use App\Tests\Support\FunctionalWebTestCase;
use App\Tests\Support\InMemoryMailer;
use App\User\Application\Notification\Mailer;
use PHPUnit\Framework\Attributes\DataProvider;

final class PublicAuthFormFeedbackTest extends FunctionalWebTestCase
{
    /** @return iterable<string, array{string, string, string, string, string, string, string}> */
    public static function registrationErrors(): iterable
    {
        yield 'name ES' => ['/es/registro', 'Crear cuenta', str_repeat('a', 81), 'valid@example.test', 'a-long-password', 'public-name', 'hasta 80 caracteres'];
        yield 'email ES' => ['/es/registro', 'Crear cuenta', 'Nome público', 'correo-malformado', 'a-long-password', 'email', 'correo electrónico válida'];
        yield 'password ES' => ['/es/registro', 'Crear cuenta', 'Nome público', 'valid@example.test', 'short', 'password', '12 caracteres'];
        yield 'name GL' => ['/gl/rexistro', 'Crear conta', str_repeat('a', 81), 'valid@example.test', 'a-long-password', 'public-name', 'ata 80 caracteres'];
        yield 'email GL' => ['/gl/rexistro', 'Crear conta', 'Nome público', 'correo-malformado', 'a-long-password', 'email', 'correo electrónico válido'];
        yield 'password GL' => ['/gl/rexistro', 'Crear conta', 'Nome público', 'valid@example.test', 'short', 'password', '12 caracteres'];
    }

    #[DataProvider('registrationErrors')]
    public function testRegistrationAssociatesErrorWithInvalidField(string $path, string $button, string $name, string $email, string $password, string $invalidId, string $message): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', $path);
        $form = $crawler->selectButton($button)->form();
        $form->disableValidation();
        $client->submit($form, ['public_name' => $name, 'email' => $email, 'password' => $password]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#registration-error', $message);
        self::assertSelectorExists(sprintf('#%s[aria-invalid="true"][aria-describedby="registration-error"]', $invalidId));
        self::assertCount(1, $client->getCrawler()->filter('form.auth-form [aria-invalid="true"]'));
        self::assertSame($name, $client->getCrawler()->filter('#public-name')->attr('value'));
        self::assertSame($email, $client->getCrawler()->filter('#email')->attr('value'));
        self::assertNull($client->getCrawler()->filter('#password')->attr('value'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function malformedRecoveryEmails(): iterable
    {
        yield 'missing recovery email' => ['/recuperar-contrasena', 'password-reset-email', ''];
        yield 'malformed recovery email' => ['/recuperar-contrasena', 'password-reset-email', 'correo-malformado'];
        yield 'missing verification email' => ['/verificar-email', 'verification-email', ''];
        yield 'malformed verification email' => ['/verificar-email', 'verification-email', 'correo-malformado'];
        yield 'missing recovery email GL' => ['/gl/recuperar-contrasinal', 'password-reset-email', ''];
        yield 'malformed recovery email GL' => ['/gl/recuperar-contrasinal', 'password-reset-email', 'correo-malformado'];
        yield 'missing verification email GL' => ['/gl/verificar-correo', 'verification-email', ''];
        yield 'malformed verification email GL' => ['/gl/verificar-correo', 'verification-email', 'correo-malformado'];
    }

    #[DataProvider('malformedRecoveryEmails')]
    public function testMalformedRecoveryEmailIsActionableAndDoesNotSendMail(string $path, string $id, string $email): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mailer = static::getContainer()->get(Mailer::class);
        self::assertInstanceOf(InMemoryMailer::class, $mailer);
        $mailer->reset();
        $crawler = $client->request('GET', $path);
        $galician = str_starts_with($path, '/gl/');
        $form = $crawler->selectButton($galician ? 'Enviar ligazón' : 'Enviar enlace')->form();
        $form->disableValidation();
        $client->submit($form, ['email' => $email]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form.auth-form [role="alert"]', $galician ? 'Introduce un enderezo de correo electrónico válido.' : 'Introduce una dirección de correo electrónico válida.');
        self::assertSelectorExists(sprintf('#%s[aria-invalid="true"]', $id));
        self::assertSame($email, $client->getCrawler()->filter('#' . $id)->attr('value'));
        self::assertSame([], $mailer->messages());
    }

    public function testRegistrationRateLimitRetainsFormAndRetryHeader(): void
    {
        $client = static::createClient();
        $email = 'invalid-email';
        for ($i = 0; $i < 6; ++$i) {
            $crawler = $client->request('GET', '/es/registro');
            $form = $crawler->selectButton('Crear cuenta')->form();
            $form->disableValidation();
            $client->submit($form, ['public_name' => 'Nome público', 'email' => $email, 'password' => 'a-long-password']);
            self::assertResponseStatusCodeSame($i < 5 ? 422 : 429);
        }
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertSelectorTextContains('#registration-error', 'espera');
        self::assertSame('Nome público', $client->getCrawler()->filter('#public-name')->attr('value'));
        self::assertSame($email, $client->getCrawler()->filter('#email')->attr('value'));
        self::assertNull($client->getCrawler()->filter('#password')->attr('value'));
    }
}
