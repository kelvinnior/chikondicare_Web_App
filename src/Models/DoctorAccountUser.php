<?php

declare(strict_types=1);

namespace App\Models;

class DoctorAccountUser extends User
{
    public function getRoleSlug(): string
    {
        return 'doctor';
    }
}