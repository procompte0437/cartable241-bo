<?php

namespace App\Models;

class Fee extends SchoolRecord
{
    protected $table = 'frais';

    protected function fieldCasts(): array
    {
        return ['amount' => 'integer'];
    }
}
