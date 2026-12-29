<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountToken extends Model
{
    protected $table = 'jetons_connexion';

    protected $fillable = ['account_id', 'token_hash', 'device', 'last_used_at', 'scope'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'scope' => 'array'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
