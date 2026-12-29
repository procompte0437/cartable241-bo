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

    /** Un lycée va de la 6e à la Tle. */
    public const TYPES = ['college' => 'Collège', 'lycee' => 'Lycée', 'autre' => 'Autre'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'trial_started_at' => 'datetime', 'paid_until' => 'datetime', 'last_sync_at' => 'datetime',
            'trial_days' => 'integer', 'terms' => 'integer', 'term_starts' => 'array', 'blocked' => 'boolean', 'rev' => 'integer',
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

    /** Premier jour pris en compte pour l'année scolaire. */
    public function yearStart(): string
    {
        return substr($this->year, 0, 4).'-08-01';
    }

    /** Début de chaque période après la première. Sans réglage : janvier et avril, ou février pour deux semestres. */
    public function termStarts(): array
    {
        $y = (int) substr($this->year, 0, 4) + 1;
        $saved = (array) $this->term_starts;

        return count($saved) === $this->terms - 1 ? array_values($saved) : ($this->terms === 2 ? ["$y-02-01"] : ["$y-01-01", "$y-04-01"]);
    }

    /** @return array{string, string|null} premier jour de la période et premier jour de la suivante */
    public function termRange(int $term): array
    {
        $starts = [$this->yearStart(), ...$this->termStarts()];

        return [$starts[$term - 1], $starts[$term] ?? null];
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

    /** Connue par le répertoire du Gabon, mais son proviseur n'a pas encore de code. */
    public function inDirectory(): bool
    {
        return $this->owner_id === null && $this->rev === 0;
    }

    /** Type choisi par l'admin, sinon d'après le nom : « CES de Ntoum » est un collège, « Collège et Lycée X » un lycée. */
    public function kind(): string
    {
        $words = explode('-', Str::slug((string) $this->name));

        return $this->type ?? match (true) {
            in_array('lycee', $words, true) => 'lycee',
            array_intersect(['college', 'ces'], $words) !== [] => 'college',
            default => 'autre',
        };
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
            'head' => $this->head, 'year' => $this->year, 'terms' => $this->terms, 'termStarts' => $this->termStarts(),
            'status' => $this->status(), 'blocked' => $this->blocked,
            'endsAt' => $this->accessEndsAt()->getTimestampMs(), 'daysLeft' => $this->daysLeft(),
        ];
    }
}
