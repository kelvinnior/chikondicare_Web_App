<?php

declare(strict_types=1);

namespace App\Models;

class Receptionist extends User
{
    public function getRoleSlug(): string
    {
        return 'receptionist';
    }
}