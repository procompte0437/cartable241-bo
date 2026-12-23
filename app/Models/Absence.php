<?php

namespace App\Models;

class Absence extends SchoolRecord
{
    protected $table = 'absences';

    protected function fieldCasts(): array
    {
        return ['justified' => 'boolean'];
    }
}
