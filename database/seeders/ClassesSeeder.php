<?php

namespace Database\Seeders;

use App\Models\ClassTemplate;
use App\Models\Level;
use App\Models\School;
use App\Models\SchoolClass;
use App\Services\ClassTemplateService;
use App\Services\SchoolDataService;
use DomainException;
use Illuminate\Database\Seeder;

/**
 * Les niveaux et leurs classes, de la 6e à la Tle, puis les classes des collèges et lycées déjà ouverts.
 * Rejouable : n'ajoute que ce qui manque, sans changer les réglages de l'admin.
 * En ligne : php artisan db:seed --class=ClassesSeeder --force
 */
class ClassesSeeder extends Seeder
{
    /** Niveaux dont les sections A à D sont créées à l'ouverture d'une école ; les autres n'ont d'office qu'une classe. */
    public const WITH_SECTIONS = ['6e', '5e', '4e', '3e', '2nde S', '2nde LE', '1ère S', '1ère B', '1ère A1', '1ère A2'];

    private const LEVELS = [
        'college' => ['6e', '5e', '4e', '3e'],
        'lycee' => ['2nde S', '2nde LE', '1ère S', '1ère B', '1ère A1', '1ère A2', 'Tle A1', 'Tle A2', 'Tle B', 'Tle C', 'Tle D'],
    ];

    public function run(ClassTemplateService $templates, SchoolDataService $data): void
    {
        $position = 0;
        $firstList = []; // ce qu'un lycée recevait avant les sections de 2nde et de 1ère
        foreach (self::LEVELS as $cycle => $names) {
            foreach ($names as $name) {
                $level = Level::query()->firstOrCreate(['name' => $name], ['cycle' => $cycle, 'position' => ++$position]);
                $sections = array_map(fn (string $letter): string => "$name $letter", ['A', 'B', 'C', 'D']);
                foreach ($cycle === 'lycee' ? [$name, ...$sections] : $sections as $class) {
                    ClassTemplate::query()->firstOrCreate(['name' => $class], ['level_id' => $level->id, 'automatic' => ($class !== $name) === in_array($name, self::WITH_SECTIONS, true)]);
                }
                array_push($firstList, ...($cycle === 'lycee' ? [$name] : $sections));
            }
        }

        $added = 0;
        foreach (School::query()->where('rev', '>', 0)->where('blocked', false)->get() as $school) {
            $classes = $school->classes()->pluck('name')->all();
            // Une école qui a déjà arrangé ses classes, ou qui les a toutes supprimées, n'est pas touchée.
            $untouched = count($classes) === count($firstList) && array_diff($firstList, $classes) === [];
            if ($untouched || ! SchoolClass::query()->where('school_id', $school->id)->exists()) {
                $added += $templates->addDefaults($school);
            }
            if ($untouched) {
                $this->removeUnused($school, $data);
            }
        }
        $this->command?->info(Level::query()->count().' niveaux, '.ClassTemplate::query()->count()." classes proposées, $added classe(s) ajoutée(s) aux écoles ouvertes.");
    }

    /** « 2nde S » laisse la place à 2nde S A, B, C et D, sauf si elle sert déjà. */
    private function removeUnused(School $school, SchoolDataService $data): void
    {
        foreach ($school->classes()->whereIn('name', self::WITH_SECTIONS)->pluck('uid') as $uid) {
            try {
                $data->destroyClass($school, $uid);
            } catch (DomainException) {
                continue; // elle a des élèves, des frais ou des notes
            }
        }
    }
}
