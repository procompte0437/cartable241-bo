<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Classe proposée aux écoles ; « automatic » : créée dès l'ouverture d'une école. */
class ClassTemplate extends Model
{
    protected $table = 'classes_proposees';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['automatic' => 'boolean'];
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }
}
