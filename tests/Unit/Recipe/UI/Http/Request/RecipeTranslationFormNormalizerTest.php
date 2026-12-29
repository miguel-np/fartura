<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recipe\UI\Http\Request;

use App\Recipe\UI\Http\Request\RecipeTranslationFormNormalizer;
use PHPUnit\Framework\TestCase;

final class RecipeTranslationFormNormalizerTest extends TestCase
{
    public function testRejectsSparseRowsWithoutReassigningTheirTextToOtherPositions(): void
    {
        $result = (new RecipeTranslationFormNormalizer())->normalize([
            'title' => ['invalid'], 'description' => ' Descrición conservada ',
            'ingredients' => [1 => ['reference' => 'sal', 'preparation' => 'mesturado']],
            'steps' => [['instruction' => 'Cociñar.']],
        ], 2, 1);
        self::assertFalse($result['valid']);
        self::assertSame('', $result['payload']['title']);
        self::assertSame('Descrición conservada', $result['payload']['description']);
        self::assertSame([['reference' => '', 'preparation' => ''], ['reference' => 'sal', 'preparation' => 'mesturado']], $result['payload']['ingredients']);
        self::assertSame([['instruction' => 'Cociñar.']], $result['payload']['steps']);
    }

    public function testNormalizesValidOrderedFormText(): void
    {
        $result = (new RecipeTranslationFormNormalizer())->normalize([
            'title' => ' Receita ', 'ingredients' => [['reference' => ' sal ']], 'steps' => [['instruction' => ' Cociñar. ']],
        ], 1, 1);
        self::assertTrue($result['valid']);
        self::assertSame('Receita', $result['payload']['title']);
        self::assertSame([['reference' => 'sal', 'preparation' => '']], $result['payload']['ingredients']);
        self::assertSame([['instruction' => 'Cociñar.']], $result['payload']['steps']);
    }
}
