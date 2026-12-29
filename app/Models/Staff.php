<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Staff extends SchoolRecord
{
    protected $table = 'personnel';

    protected function fieldCasts(): array
    {
        return ['subject_uids' => 'array', 'disabled' => 'boolean'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function isDirection(): bool
    {
        return $this->role === 'direction';
    }

    public function isTeacher(): bool
    {
        return ! $this->isDirection() && ! $this->isCenseur();
    }

    /** Il voit toutes les classes et distribue leurs codes, sans rien configurer. */
    public function isCenseur(): bool
    {
        return $this->role === 'censeur';
    }

    public function roleName(): string
    {
        return ['direction' => 'Direction', 'censeur' => 'Censeur'][$this->role] ?? 'Enseignant';
    }
}
