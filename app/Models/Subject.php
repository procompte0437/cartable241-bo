<?php

namespace App\Models;

class Subject extends SchoolRecord
{
    protected $table = 'subjects';

    protected function fieldCasts(): array
    {
        return ['position' => 'integer'];
    }
}
