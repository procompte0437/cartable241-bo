<?php

namespace App\Services;

use App\Models\ClassTemplate;
use App\Models\Level;
use App\Models\School;
use App\Models\SchoolClass;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Donne à une école les classes du référentiel : 6e à 3e pour un collège, 6e à Tle pour un lycée. */
class ClassTemplateService
{
    public function __construct(private SyncService $sync) {}

    /**
     * Niveaux qui conviennent à l'école, avec seulement les classes qu'elle n'a pas encore.
     *
     * @return Collection<int, Level>
     */
    public function missing(School $school): Collection
    {
        $known = $school->classes()->pluck('name')->map(StudentImportService::classKey(...))->flip();

        return Level::tree()->filter(fn (Level $l) => $school->kind() !== 'college' || $l->cycle === 'college')
            ->each(fn (Level $l) => $l->setRelation('classes', $l->classes->reject(fn (ClassTemplate $c) => $known->has(StudentImportService::classKey($c->name)))->values()))
            ->filter(fn (Level $l) => $l->classes->isNotEmpty())->values();
    }

    /** Une école qui vient d'ouvrir reçoit ses classes, si l'on sait que c'est un collège ou un lycée. */
    public function open(School $school): int
    {
        return $school->classes()->exists() ? 0 : $this->addDefaults($school);
    }

    /** Les classes créées d'office qui manquent encore à un collège ou à un lycée. */
    public function addDefaults(School $school): int
    {
        if ($school->kind() === 'autre') {
            return 0;
        }

        return $this->add($school, $this->missing($school)->flatMap->classes->where('automatic', true)->pluck('id')->all());
    }

    /**
     * @param  list<int>  $ids  classes du référentiel
     * @return int classes créées
     */
    public function add(School $school, array $ids): int
    {
        return DB::transaction(function () use ($school, $ids) {
            $school = School::query()->lockForUpdate()->findOrFail($school->id);
            $names = $this->missing($school)->flatMap->classes->whereIn('id', $ids)->pluck('name')
                ->unique(StudentImportService::classKey(...))->values();
            $position = (int) $school->classes()->max('position');
            $now = now()->getTimestampMs();
            $rows = $names->map(fn (string $name, int $i) => ['uid' => 'k'.Str::lower(Str::random(16)), 'name' => $name, 'position' => $position + $i + 1, 'updatedAt' => $now])->all();
            if ($rows !== []) {
                $this->sync->administer($school, ['classes' => $rows]);
                $this->arrange($school);
            }

            return count($rows);
        });
    }

    /** Range les classes dans l'ordre des niveaux ; celles d'un autre niveau (CM2…) gardent leur ordre, à la fin. */
    public function arrange(School $school): void
    {
        $levels = Level::tree()->map(fn (Level $l) => StudentImportService::classKey($l->name));
        $rank = function (SchoolClass $class) use ($levels): array {
            $key = StudentImportService::classKey($class->name);
            $level = $levels->filter(fn (string $l) => $l !== '' && str_starts_with($key, $l))->sortByDesc(fn (string $l) => strlen($l))->keys()->first();

            return $level === null ? [PHP_INT_MAX, $class->position, $key] : [$level, 0, $key];
        };
        $rows = [];
        foreach ($school->classes()->get()->sortBy($rank)->values() as $i => $class) {
            if ($class->position !== $i + 1) {
                $rows[] = ['position' => $i + 1, 'updatedAt' => max(now()->getTimestampMs(), $class->client_updated_at + 1)] + $class->attributesToArray();
            }
        }
        if ($rows !== []) {
            $this->sync->administer($school, ['classes' => $rows]);
        }
    }
}
