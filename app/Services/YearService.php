<?php

namespace App\Services;

use App\Models\Fee;
use App\Models\Payment;
use App\Models\Remark;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\Student;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Passage à l'année scolaire suivante. Les évaluations, notes et bulletins de l'année finie
 * sont gardés avec leur année ; les appréciations, déjà figées dans les bulletins, repartent à vide.
 */
class YearService
{
    public const OUT = 'out';

    /** @param  array<string, string>  $moves  uid de l'élève => uid de sa nouvelle classe, ou « out » s'il part */
    public function next(School $school, string $from, array $moves, bool $copyFees): School
    {
        return DB::transaction(function () use ($school, $from, $moves, $copyFees) {
            $locked = School::query()->lockForUpdate()->findOrFail($school->id);
            abort_if($locked->year !== $from, 422, 'L\'année a déjà été changée. Synchronisez puis vérifiez.');
            $classes = SchoolClass::query()->where('school_id', $locked->id)->where('deleted', false)->pluck('uid')->all();
            $students = Student::query()->where('school_id', $locked->id)->where('deleted', false)->get();
            $waiting = $students->filter(fn (Student $s) => $s->class_uid !== null && ! isset($moves[$s->uid]))->count();
            abort_if($waiting > 0, 422, $waiting.' élève(s) sans décision. Choisissez leur classe pour l\'année suivante.');
            abort_if(array_diff($moves, [...$classes, self::OUT]) !== [], 422, 'Une des classes choisies n\'existe plus.');

            $first = (int) substr($from, 0, 4) + 1;
            $next = $first.'-'.($first + 1);
            $now = now()->getTimestampMs();
            $touch = function (SchoolRecord $r, array $values) use ($locked, $now) {
                $r->forceFill($values + ['client_updated_at' => $now, 'rev' => ++$locked->rev])->save();
            };
            $new = fn (string $model, string $prefix) => new $model(['school_id' => $locked->id, 'uid' => $prefix.strtolower((string) Str::ulid())]);

            $fees = Fee::query()->where('school_id', $locked->id)->where('deleted', false)->where('year', $from)->get();
            $payments = Payment::query()->where('school_id', $locked->id)->where('deleted', false)->where('year', $from)->where('cancelled', false)->get()->groupBy('student_uid');
            $today = now()->format('Y-m-d');
            foreach ($students as $s) {
                $due = $fees->filter(fn (Fee $f) => $f->student_uid ? $f->student_uid === $s->uid : $s->class_uid !== null && in_array($f->class_uid, [null, $s->class_uid], true))->sum('amount');
                $left = $due - ($payments->get($s->uid)?->sum('amount') ?? 0);
                if ($left > 0) { // la dette suit l'élève, même s'il part
                    $touch($new(Fee::class, 'fr'), ['name' => 'Reste '.$from, 'student_uid' => $s->uid, 'year' => $next, 'amount' => $left, 'due_on' => $today]);
                } elseif ($left < 0) {
                    $touch($new(Payment::class, 'pa'), ['student_uid' => $s->uid, 'year' => $next, 'amount' => -$left, 'paid_on' => $today, 'method' => 'remise', 'number' => 'AV-'.Str::upper(Str::random(8)), 'reference' => 'Trop-perçu '.$from]);
                }
                if (isset($moves[$s->uid])) {
                    $s->historyYear = $next; // un redoublant garde sa classe, mais commence une nouvelle année
                    $touch($s, ['class_uid' => $moves[$s->uid] === self::OUT ? null : $moves[$s->uid]]);
                }
            }

            if ($copyFees) {
                foreach ($fees->whereNull('student_uid') as $f) {
                    $touch($new(Fee::class, 'fc'), ['name' => $f->name, 'class_uid' => $f->class_uid, 'year' => $next, 'amount' => $f->amount,
                        'due_on' => $f->due_on ? Carbon::parse($f->due_on)->addYearNoOverflow()->format('Y-m-d') : null]);
                }
            }
            foreach (Remark::query()->where('school_id', $locked->id)->where('deleted', false)->get() as $r) {
                $touch($r, ['deleted' => true]);
            }

            $locked->year = $next;
            $locked->term_starts = null;
            $locked->save();

            return $locked;
        });
    }
}
