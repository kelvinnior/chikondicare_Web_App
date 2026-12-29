<?php

declare(strict_types=1);

namespace App\Models;

class Attendant extends User
{
    public function getRoleSlug(): string
    {
        return 'attendant';
    }
}