<?php

namespace App\Models;

class SchoolClass extends SchoolRecord
{
    protected $table = 'school_classes';

    protected function fieldCasts(): array
    {
        return ['position' => 'integer'];
    }
}
