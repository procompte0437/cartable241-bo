<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Staff extends SchoolRecord
{
    protected $table = 'personnel';

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function isDirection(): bool
    {
        return $this->role === 'direction';
    }
}
