<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    protected $table = 'comptes';

    protected $fillable = ['phone', 'name', 'code_hash', 'blocked', 'last_sync_at', 'last_device'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['blocked' => 'boolean', 'last_sync_at' => 'datetime'];
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(AccountToken::class);
    }

    /** Ses postes dans les écoles. */
    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class)->where('deleted', false);
    }

    /** Ses enfants (parent) ou lui-même (élève). */
    public function links(): HasMany
    {
        return $this->hasMany(StudentLink::class);
    }
}
