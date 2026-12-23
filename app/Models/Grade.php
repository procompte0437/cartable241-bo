<?php

namespace App\Models;

class Grade extends SchoolRecord
{
    protected $table = 'grades';

    protected function fieldCasts(): array
    {
        return ['value' => 'float', 'absent' => 'boolean'];
    }
}
