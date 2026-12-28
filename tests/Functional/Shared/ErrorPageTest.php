<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Support\FunctionalWebTestCase;

final class ErrorPageTest extends FunctionalWebTestCase
{
    public function testSpanishNotFoundPageExplainsWhatHappenedAndOffersANextStep(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/es/pagina-que-no-existe');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('No hemos encontrado esta página', trim($crawler->filter('h1')->text()));
        self::assertStringContainsString(
            'Puede que la dirección haya cambiado o que la página ya no esté disponible.',
            $crawler->filter('.empty-state')->text(),
        );
        self::assertSame(1, $crawler->filterXPath('//a[normalize-space(.)="Volver al inicio"]')->count());
    }

    public function testGalicianNotFoundPageIsLocalizedAndOffersANextStep(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/gl/receitas/receita-que-non-existe');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('Non atopamos esta páxina', trim($crawler->filter('h1')->text()));
        self::assertStringContainsString(
            'Pode que o enderezo cambiase ou que a páxina xa non estea dispoñible.',
            $crawler->filter('.empty-state')->text(),
        );
        self::assertSame(1, $crawler->filterXPath('//a[normalize-space(.)="Volver ao inicio"]')->count());
    }
}
