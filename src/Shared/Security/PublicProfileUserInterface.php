<?php

declare(strict_types=1);

namespace App\Shared\Security;

interface PublicProfileUserInterface extends IdentifiableUserInterface
{
    public function publicDisplayName(): ?string;
}
