<?php

namespace App\Models;

class Notice extends SchoolRecord
{
    protected $table = 'messages';

    protected function fieldCasts(): array
    {
        return ['sent_at' => 'integer', 'images' => 'array'];
    }
}
