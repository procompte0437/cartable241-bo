<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class City extends Model
{
    protected $table = 'villes';

    protected $guarded = ['id'];

    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    public function schools(): HasMany
    {
        return $this->hasMany(School::class);
    }

    /**
     * Ville d'une école : celle choisie dans la liste, sinon le nom tapé par une ancienne
     * version de l'application, rattaché au référentiel quand il n'y a pas de doute.
     *
     * @return array{city_id:?int, city:?string}
     */
    public static function fields(array $data): array
    {
        $city = empty($data['city_id']) ? null : self::query()->find($data['city_id']);
        $typed = Str::limit(trim((string) ($data['city'] ?? '')), 60, '');
        if (! $city && $typed !== '') {
            $same = self::query()->get()->filter(fn (City $c) => Str::slug($c->name) === Str::slug($typed));
            $city = $same->count() === 1 ? $same->first() : null;
        }

        return ['city_id' => $city?->id, 'city' => $city?->name ?? ($typed ?: null)];
    }
}
