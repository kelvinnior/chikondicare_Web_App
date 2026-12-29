<?php

declare(strict_types=1);

namespace App\Models;

class Administrator extends User
{
    public function getRoleSlug(): string
    {
        return 'administrator';
    }
}