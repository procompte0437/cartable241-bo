<?php

namespace App\Models;

class Report extends SchoolRecord
{
    protected $table = 'reports';

    protected function fieldCasts(): array
    {
        return ['term' => 'integer', 'data' => 'array'];
    }
}
