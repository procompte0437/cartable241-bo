<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\Account;
use App\Models\Alert;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentLink;
use Illuminate\Support\Carbon;

/** Prévient les parents d'une absence ou d'un retard. Leur téléphone relève ces alertes en arrière-plan. */
class AlertService
{
    /** Un appel envoyé très en retard n'alarme plus personne : il reste visible dans l'application. */
    private const MAX_AGE_DAYS = 7;

    /** $before et $after : 'absence', 'retard', ou null si l'élève est présent. */
    public function absenceChanged(Absence $absence, ?string $before, ?string $after): void
    {
        if ($before === $after || $absence->day < now()->subDays(self::MAX_AGE_DAYS)->format('Y-m-d')) {
            return;
        }
        $student = Student::query()->with('school')->where('school_id', $absence->school_id)->where('uid', $absence->student_uid)->first();
        if (! $student) {
            return;
        }
        $class = SchoolClass::query()->where('school_id', $absence->school_id)->where('uid', $student->class_uid)->value('name');
        $slot = ['M' => 'matin', 'A' => 'après-midi'][$absence->slot] ?? 'à '.(int) $absence->slot.' h';
        $when = Carbon::parse($absence->day)->locale('fr')->isoFormat('dddd D MMMM').', '.$slot;
        $who = $student->fullName().($class ? ' ('.$class.')' : '');

        foreach (StudentLink::query()->where('student_id', $student->id)->where('relation', 'parent')->pluck('account_id') as $account) {
            $mine = Alert::query()->where('account_id', $account)->where('student_id', $student->id)->where('absence_uid', $absence->uid);
            // Erreur d'appel corrigée avant que le parent l'apprenne : rien à annoncer.
            (clone $mine)->whereNull('sent_at')->delete();
            $told = $mine->latest('id')->value('kind'); // ce que le parent croit aujourd'hui
            if ($told === $after) {
                continue;
            }
            $what = ['absence' => 'Absence signalée', 'retard' => 'Retard signalé'][$after] ?? 'Élève présent';
            Alert::query()->create([
                'account_id' => $account, 'student_id' => $student->id, 'absence_uid' => $absence->uid, 'kind' => $after,
                'title' => $told === null ? $what : 'Correction : '.mb_strtolower($what),
                'body' => $who.' : '.$when.'. '.$student->school->name,
            ]);
        }
    }

    /** Alertes reçues depuis $after. Sans curseur (premier appel du téléphone), rien d'ancien n'est annoncé. */
    public function since(Account $account, ?int $after): array
    {
        Alert::query()->where('account_id', $account->id)->where('created_at', '<', now()->subDays(30))->delete();
        $mine = Alert::query()->where('account_id', $account->id);
        if ($after === null) {
            return ['alerts' => [], 'last' => (int) $mine->max('id')];
        }
        $students = $account->links()->where('relation', 'parent')->pluck('student_id');
        $rows = $mine->where('id', '>', $after)->where('created_at', '>=', now()->subDays(self::MAX_AGE_DAYS))->whereIn('student_id', $students)->orderBy('id')->limit(20)->get();
        Alert::query()->whereIn('id', $rows->pluck('id'))->whereNull('sent_at')->update(['sent_at' => now()]);

        return [
            'alerts' => $rows->map(fn (Alert $a) => ['key' => $a->student_id.'.'.$a->absence_uid, 'title' => $a->title, 'body' => $a->body])->all(),
            'last' => $rows->last()->id ?? $after,
        ];
    }
}
