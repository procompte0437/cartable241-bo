<?php

namespace App\Services;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Un élève s'inscrit lui-même : établissement, classe, photo, nom. Sans compte ni code.
 * Rien de ce qui est déjà enregistré n'est montré ici : ni les noms, ni les photos de la classe.
 */
class SignupService
{
    /** Au-delà, ce n'est plus une classe : on arrête un envoi abusif. */
    public const MAX_STUDENTS = 150;

    /** @return Collection<int, SchoolClass> */
    public function classes(School $school): Collection
    {
        $this->ensureOpen($school);

        return $school->classes()->orderBy('position')->orderBy('name')->get(['uid', 'name', 'level']);
    }

    /**
     * L'identifiant vient du téléphone : un envoi répété après une coupure n'inscrit pas deux fois.
     *
     * @param  array{uid: string, class: string, last_name: string, first_name: string}  $data
     */
    public function register(School $school, array $data, string $photo): void
    {
        $this->ensureOpen($school);

        DB::transaction(function () use ($school, $data, $photo) {
            $locked = School::query()->lockForUpdate()->findOrFail($school->id);
            if (Student::query()->where('school_id', $locked->id)->where('uid', $data['uid'])->exists()) {
                return;
            }
            abort_unless($locked->classes()->where('uid', $data['class'])->exists(), 422, 'Cette classe n\'existe plus. Choisis ta classe de nouveau.');

            $class = $locked->students()->where('class_uid', $data['class'])->get();
            $key = self::nameKey($data['last_name'].' '.$data['first_name']);
            $student = $class->first(fn (Student $s) => self::nameKey($s->fullName()) === $key);
            abort_if($student?->photo_hash !== null, 422, 'Ce nom est déjà inscrit dans cette classe. Parles-en à ton enseignant.');

            if ($student === null) { // sinon l'école l'avait déjà écrit : il ne manquait que sa photo
                abort_if($class->count() >= self::MAX_STUDENTS, 422, 'Cette classe est complète. Parles-en à ton enseignant.');
                $student = new Student(['school_id' => $locked->id, 'uid' => $data['uid']]);
                $student->fill([
                    'class_uid' => $data['class'], 'last_name' => $data['last_name'], 'first_name' => $data['first_name'], 'self_signup' => true,
                    'parent_code' => AccountService::inviteCode('P'), 'student_code' => AccountService::inviteCode('S'),
                    'client_updated_at' => now()->getTimestampMs(), 'rev' => ++$locked->rev,
                ])->save();
                $locked->save();
            }
            app(StudentPhotoService::class)->store($locked->id, $student->uid, $photo);
            app(AlertService::class)->signedUp($locked, $student);
        });
    }

    /** « Aïcha MBA » et « Mba Aïcha » sont la même personne. */
    public static function nameKey(string $name): string
    {
        $words = explode('-', Str::slug($name));
        sort($words);

        return implode('-', $words);
    }

    private function ensureOpen(School $school): void
    {
        abort_if($school->inDirectory() || $school->blocked || $school->isExpired(), 422, 'Cet établissement n\'utilise pas encore Cartable241.');
    }
}
