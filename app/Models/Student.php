<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Student extends SchoolRecord
{
    protected $table = 'eleves';

    protected function fieldCasts(): array
    {
        return ['parents' => 'integer', 'has_account' => 'boolean', 'self_signup' => 'boolean'];
    }

    public function links(): HasMany
    {
        return $this->hasMany(StudentLink::class);
    }

    public function fullName(): string
    {
        return trim($this->last_name.' '.$this->first_name);
    }
}
