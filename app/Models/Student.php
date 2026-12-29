<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Student extends SchoolRecord
{
    protected $table = 'eleves';

    protected function fieldCasts(): array
    {
        return ['parents' => 'integer', 'has_account' => 'boolean', 'self_signup' => 'boolean', 'class_history' => 'array'];
    }

    /** Année à inscrire dans le parcours pendant le passage d'année ; sinon celle de l'école. */
    public ?string $historyYear = null;

    protected static function booted(): void
    {
        static::saving(function (Student $student) {
            if (! $student->deleted && ($student->historyYear !== null || ! $student->exists || $student->isDirty('class_uid'))) {
                $student->recordClass($student->historyYear ?? $student->school->year);
            }
        });
    }

    /** Une erreur corrigée le jour même remplace la ligne ; un vrai changement en ajoute une. */
    private function recordClass(string $year): void
    {
        $rows = (array) $this->class_history;
        $last = end($rows) ?: null;
        if (($last === null && $this->class_uid === null) || ($last && $last['year'] === $year && $last['class_uid'] === $this->class_uid)) {
            return;
        }
        $today = now()->format('Y-m-d');
        if ($last && $last['year'] === $year && $last['at'] === $today) {
            array_pop($rows);
            $last = end($rows) ?: null;
        }
        if (! $last || $last['year'] !== $year || $last['class_uid'] !== $this->class_uid) {
            $rows[] = ['year' => $year, 'class_uid' => $this->class_uid, 'class' => SchoolClass::query()->where('school_id', $this->school_id)->where('uid', $this->class_uid)->value('name'), 'at' => $today];
        }
        $this->class_history = $rows;
    }

    public function links(): HasMany
    {
        return $this->hasMany(StudentLink::class);
    }

    public function fullName(): string
    {
        return trim($this->last_name.' '.$this->first_name);
    }
}
