<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Infrastructure\Persistence\Doctrine\RecipeLocalizationReadMapper;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class RecipeLocalizationReadMapperTest extends TestCase
{
    public function testPostgresqlBooleanAndVersionAreDecodedWithoutAdditionalQuery(): void
    {
        $localization = RecipeLocalizationReadMapper::map($this->row());
        self::assertSame(2, $localization->versionNumber());
        self::assertFalse($localization->isPublished());
        self::assertSame([['position' => 1, 'reference' => 'harina', 'preparation' => null]], $localization->ingredientText());
        self::assertSame([['position' => 1, 'instruction' => 'Preparar.']], $localization->stepText());
    }

    public function testMalformedLocalizationEntryIsRejected(): void
    {
        $row = $this->row();
        $row['ingredient_text'] = '[{"position":1,"reference":["invalid"],"preparation":null}]';
        $this->expectException(UnexpectedValueException::class);
        RecipeLocalizationReadMapper::map($row);
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        return [
            'recipe_id' => '00000000-0000-7000-8000-000000000001',
            'version_number' => '2',
            'locale' => 'es',
            'slug' => 'receta-prueba',
            'title' => 'Receta de prueba',
            'description' => null,
            'ingredient_text' => '[{"position":1,"reference":"harina","preparation":null}]',
            'step_text' => '[{"position":1,"instruction":"Preparar."}]',
            'is_published' => 'f',
            'published_at' => null,
            'modified_at' => null,
        ];
    }
}
