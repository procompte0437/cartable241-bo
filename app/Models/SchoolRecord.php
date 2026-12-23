<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ligne d'une école, synchronisée avec les téléphones. Les valeurs sont nettoyées par SyncService. */
abstract class SchoolRecord extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['deleted' => 'boolean', 'client_updated_at' => 'integer', 'rev' => 'integer'] + $this->fieldCasts();
    }

    protected function fieldCasts(): array
    {
        return [];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
