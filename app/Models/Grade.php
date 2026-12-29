<?php

namespace App\Models;

class Grade extends SchoolRecord
{
    protected $table = 'notes';

    protected function fieldCasts(): array
    {
        return ['value' => 'float', 'absent' => 'boolean', 'history' => 'array'];
    }
}
