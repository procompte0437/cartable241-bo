<?php

namespace App\Models;

class Course extends SchoolRecord
{
    protected $table = 'enseignements';

    protected function fieldCasts(): array
    {
        return ['coef' => 'float'];
    }
}
