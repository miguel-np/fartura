<?php

declare(strict_types=1);

namespace App\Recipe\UI\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class RecipeCreateRequest
{
    /**
     * @param list<array<string, mixed>> $ingredients
     * @param list<array<string, mixed>> $steps
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 180)]
        public string $title = '',
        #[Assert\NotBlank]
        #[Assert\Length(max: 180)]
        #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public string $slug = '',
        #[Assert\Length(max: 5000)]
        public ?string $description = null,
        #[Assert\PositiveOrZero]
        public ?int $prepMinutes = null,
        #[Assert\PositiveOrZero]
        public ?int $cookMinutes = null,
        #[Assert\Positive]
        public ?int $servings = null,
        #[Assert\Length(max: 30)]
        public ?string $difficulty = null,
        #[Assert\Count(max: 100)]
        #[Assert\All([
            new Assert\Type('array'),
            new Assert\Collection(
                fields: [
                    'reference' => new Assert\Required([
                        new Assert\Type('string'),
                        new Assert\NotBlank,
                        new Assert\Length(max: 180),
                    ]),
                    'quantity' => new Assert\Optional([
                        new Assert\Type(['string', 'int', 'float']),
                        new Assert\Length(max: 40),
                    ]),
                    'unit' => new Assert\Optional([
                        new Assert\Type('string'),
                        new Assert\Length(max: 40),
                    ]),
                    'preparation' => new Assert\Optional([
                        new Assert\Type('string'),
                        new Assert\Length(max: 180),
                    ]),
                    'optional' => new Assert\Optional([
                        new Assert\Type('bool'),
                    ]),
                ],
                allowExtraFields: false,
                allowMissingFields: true,
            ),
        ])]
        public array $ingredients = [],
        #[Assert\Count(max: 100)]
        #[Assert\All([
            new Assert\Type('array'),
            new Assert\Collection(
                fields: [
                    'instruction' => new Assert\Required([
                        new Assert\Type('string'),
                        new Assert\NotBlank,
                        new Assert\Length(max: 5000),
                    ]),
                    'durationSeconds' => new Assert\Optional([
                        new Assert\Type('int'),
                        new Assert\PositiveOrZero,
                    ]),
                    'temperatureCelsius' => new Assert\Optional([
                        new Assert\Type('int'),
                        new Assert\Range(min: -100, max: 400),
                    ]),
                ],
                allowExtraFields: false,
                allowMissingFields: true,
            ),
        ])]
        public array $steps = [],
    ) {}
}
