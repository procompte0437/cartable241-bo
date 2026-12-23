<?php

namespace App\Models;

class Notice extends SchoolRecord
{
    protected $table = 'notices';

    protected function fieldCasts(): array
    {
        return ['sent_at' => 'integer'];
    }
}
