<?php

namespace App\Models;

class Course extends SchoolRecord
{
    protected $table = 'courses';

    protected function fieldCasts(): array
    {
        return ['coef' => 'float'];
    }
}
