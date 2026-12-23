<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Province extends Model
{
    protected $guarded = ['id'];

    public function cities(): HasMany
    {
        return $this->hasMany(City::class);
    }

    /** Provinces et leurs villes, dans l'ordre alphabétique sans tenir compte des accents. */
    public static function tree(): Collection
    {
        $order = fn (Model $m) => str($m->name)->slug()->toString();

        return self::query()->with('cities')->get()->sortBy($order)->values()
            ->each(fn (Province $p) => $p->setRelation('cities', $p->cities->sortBy($order)->values()));
    }
}
