<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Security;

use App\Shared\Security\LocalReturnPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalReturnPathTest extends TestCase
{
    #[DataProvider('targets')]
    public function testOnlyLocalPathsArePreserved(mixed $input, string $expected): void
    {
        self::assertSame($expected, LocalReturnPath::sanitize($input));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function targets(): iterable
    {
        yield 'local path' => ['/es/recetas/receta', '/es/recetas/receta'];
        yield 'query and fragment' => ['/es/buscar?q=patata%20cocida#resultados', '/es/buscar?q=patata%20cocida#resultados'];
        yield 'encoded query separator' => ['/es/buscar?q=%5C', '/es/buscar?q=%5C'];
        yield 'missing' => [null, '/'];
        yield 'array' => [['/es'], '/'];
        yield 'absolute' => ['https://outside.example.test/', '/'];
        yield 'network path' => ['//outside.example.test', '/'];
        yield 'backslash authority' => ['/\\outside.example.test', '/'];
        yield 'encoded leading separator' => ['/%5coutside.example.test', '/'];
        yield 'encoded leading slash' => ['/%2Foutside.example.test', '/'];
        yield 'tab normalized by browsers' => ["/\t/outside.example.test", '/'];
        yield 'newline' => ["/es\n/receta", '/'];
    }
}
