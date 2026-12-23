<?php

namespace App\Models;

class Remark extends SchoolRecord
{
    protected $table = 'remarks';

    protected function fieldCasts(): array
    {
        return ['term' => 'integer'];
    }
}
