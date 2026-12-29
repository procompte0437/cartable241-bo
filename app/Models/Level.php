<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/** Niveau du référentiel (6e, 1ère S…) : il sert à proposer et à ranger les classes, une école n'a que des classes. */
class Level extends Model
{
    public const CYCLES = ['college' => 'Collège', 'lycee' => 'Lycée'];

    protected $table = 'niveaux';

    protected $guarded = ['id'];

    public function classes(): HasMany
    {
        return $this->hasMany(ClassTemplate::class);
    }

    /** @return Collection<int, Level> dans l'ordre, chacun avec ses classes */
    public static function tree(): Collection
    {
        return self::query()->orderBy('position')->orderBy('id')->with(['classes' => fn ($q) => $q->orderBy('name')])->get();
    }
}
