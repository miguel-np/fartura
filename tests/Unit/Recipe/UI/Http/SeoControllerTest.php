<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\UI\Http;

use App\Recipe\Domain\Repository\RecipeLocalizationRepository;
use App\Recipe\UI\Http\SeoController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SeoControllerTest extends TestCase
{
    public function testSitemapIndexRejectsMoreThanTheProtocolFileLimit(): void
    {
        $localizations = $this->createMock(RecipeLocalizationRepository::class);
        $localizations
            ->expects(self::exactly(2))
            ->method('countPublished')
            ->willReturn(1_250_000_000);
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::never())->method('generate');

        $controller = new SeoController($localizations, $urls);

        $this->expectException(ServiceUnavailableHttpException::class);
        $controller->sitemapIndex(Request::create('https://fartura.example/sitemap.xml'));
    }
}
