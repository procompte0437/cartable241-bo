<?php

namespace App\Models;

class Remark extends SchoolRecord
{
    protected $table = 'appreciations';

    protected function fieldCasts(): array
    {
        return ['term' => 'integer'];
    }
}
