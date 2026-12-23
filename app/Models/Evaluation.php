<?php

namespace App\Models;

class Evaluation extends SchoolRecord
{
    protected $table = 'evaluations';

    protected function fieldCasts(): array
    {
        return ['term' => 'integer', 'max' => 'float', 'weight' => 'float'];
    }
}
