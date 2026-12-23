<?php

namespace App\Models;

class SchoolClass extends SchoolRecord
{
    protected $table = 'classes';

    protected function fieldCasts(): array
    {
        return ['position' => 'integer'];
    }
}
