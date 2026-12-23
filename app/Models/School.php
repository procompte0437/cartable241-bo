<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** C'est l'école qui s'abonne. Les familles ne paient rien. */
class School extends Model
{
    protected $table = 'ecoles';

    public const DEFAULT_TRIAL_DAYS = 90;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'trial_started_at' => 'datetime', 'paid_until' => 'datetime', 'last_sync_at' => 'datetime',
            'trial_days' => 'integer', 'terms' => 'integer', 'blocked' => 'boolean', 'rev' => 'integer',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'owner_id');
    }

    /** Ville du référentiel ; « city » en garde le nom. */
    public function place(): BelongsTo
    {
        return $this->belongsTo(City::class, 'city_id');
    }

    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class)->where('deleted', false);
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class)->where('deleted', false);
    }

    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class)->where('deleted', false);
    }

    public static function globalTrialDays(): int
    {
        return max(0, (int) Setting::getValue('trial_days_default', (string) self::DEFAULT_TRIAL_DAYS));
    }

    public function effectiveTrialDays(): int
    {
        return $this->trial_days ?? self::globalTrialDays();
    }

    /** Fin d'abonnement si elle est plus loin que la fin d'essai. */
    public function accessEndsAt(): CarbonInterface
    {
        $trialEnd = $this->trial_started_at->copy()->addDays($this->effectiveTrialDays());

        return $this->paid_until && $this->paid_until->greaterThan($trialEnd) ? $this->paid_until : $trialEnd;
    }

    public function isExpired(): bool
    {
        return now()->greaterThanOrEqualTo($this->accessEndsAt());
    }

    public function daysLeft(): int
    {
        return max(0, (int) ceil(now()->diffInSeconds($this->accessEndsAt(), false) / 86400));
    }

    /** Connue par le répertoire du Gabon, mais aucune direction ne l'a encore ouverte. */
    public function inDirectory(): bool
    {
        return $this->owner_id === null && $this->rev === 0;
    }

    /** Compare deux écoles sans tenir compte des accents ni des majuscules. */
    public static function directoryKey(string $name, ?string $city): string
    {
        return Str::slug($name).'|'.Str::slug((string) $city);
    }

    /** bloque, repertoire, expire, abonne ou essai. */
    public function status(): string
    {
        return match (true) {
            $this->blocked => 'bloque',
            $this->inDirectory() => 'repertoire',
            $this->isExpired() => 'expire',
            (bool) $this->paid_until?->isFuture() => 'abonne',
            default => 'essai',
        };
    }

    /** Ce que les téléphones de l'école gardent, aussi hors ligne. */
    public function payload(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'city' => $this->city, 'cityId' => $this->city_id, 'province' => $this->place?->province?->name, 'provinceId' => $this->place?->province_id, 'phone' => $this->phone,
            'head' => $this->head, 'year' => $this->year, 'terms' => $this->terms,
            'status' => $this->status(), 'blocked' => $this->blocked,
            'endsAt' => $this->accessEndsAt()->getTimestampMs(), 'daysLeft' => $this->daysLeft(),
        ];
    }
}
