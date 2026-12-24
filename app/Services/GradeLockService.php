<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Evaluation;
use App\Models\Grade;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;

/**
 * Une note se corrige librement pendant une heure. Ensuite, un enseignant a besoin
 * du code de la classe, remis par l'administration ou le censeur.
 */
class GradeLockService
{
    /** Même durée que GRADE_FREE dans store.js. */
    private const FREE_MS = 3_600_000;

    /** Une horloge de téléphone reculée ne prolonge pas le délai plus longtemps que cela. */
    private const SERVER_HOURS = 72;

    /** @param  array<string, mixed>  $values */
    public function needsCode(string $table, SchoolRecord $record, array $values, bool $deleted, int $updatedAt): bool
    {
        if (! $record->exists || $record->deleted) {
            return false;
        }
        if ($record instanceof Grade) {
            $filled = $record->absent || $record->value !== null;
            $changed = $deleted || (bool) $record->absent !== $values['absent'] || self::number($record->value) !== self::number($values['value']);

            return $filled && $changed && $this->isOld($record, $updatedAt);
        }
        if ($record instanceof Evaluation) {
            $changed = $deleted || $record->course_uid !== $values['course_uid'] || (int) $record->term !== $values['term']
                || self::number($record->max) !== self::number($values['max']) || self::number($record->weight) !== self::number($values['weight']);

            return $changed && Grade::query()->where('school_id', $record->school_id)->where('eval_uid', $record->uid)->where('deleted', false)
                ->where(fn ($q) => $q->whereNotNull('value')->orWhere('absent', true))->get()
                ->contains(fn (Grade $grade) => $this->isOld($grade, $updatedAt));
        }

        return false;
    }

    /** Le code donné est-il celui de la classe de cette note ou de cette évaluation ? */
    public function opens(SchoolRecord $record, mixed $code): bool
    {
        $evaluation = $record instanceof Evaluation ? $record
            : Evaluation::query()->where('school_id', $record->school_id)->where('uid', $record->eval_uid)->first();
        $class = Course::query()->where('school_id', $record->school_id)->where('uid', $evaluation?->course_uid)->value('class_uid');

        return $class !== null && $this->matches($record->school_id, $class, $code);
    }

    public function matches(int $schoolId, string $classUid, mixed $code): bool
    {
        $expected = SchoolClass::query()->where('school_id', $schoolId)->where('uid', $classUid)->where('deleted', false)->value('grades_code');

        return $expected !== null && is_string($code) && hash_equals($expected, AccountService::normalizeInvite($code));
    }

    private function isOld(Grade $grade, int $updatedAt): bool
    {
        return $updatedAt - $grade->client_updated_at > self::FREE_MS || $grade->updated_at->lt(now()->subHours(self::SERVER_HOURS));
    }

    private static function number(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 2);
    }
}
