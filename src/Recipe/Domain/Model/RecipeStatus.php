<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Model;

enum RecipeStatus: string
{
    case Draft = 'draft';
    case Review = 'review';
    case Scheduled = 'scheduled';
    case Published = 'published';
    case Archived = 'archived';
}
