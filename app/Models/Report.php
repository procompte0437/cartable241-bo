<?php

namespace App\Models;

class Report extends SchoolRecord
{
    protected $table = 'bulletins';

    protected function fieldCasts(): array
    {
        return ['term' => 'integer', 'data' => 'array'];
    }
}
