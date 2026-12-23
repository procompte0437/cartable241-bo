<?php

namespace App\Models;

class Subject extends SchoolRecord
{
    protected $table = 'matieres';

    protected function fieldCasts(): array
    {
        return ['position' => 'integer'];
    }
}
