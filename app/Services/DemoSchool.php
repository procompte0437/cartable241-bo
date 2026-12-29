<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\Account;
use App\Models\Staff;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** École fictive complète, créée en passant par les mêmes services que l'application. */
class DemoSchool
{
    private const CODE = '241241';

    private const PHONES = ['direction' => '060000001', 'enseignant' => '060000002', 'parent' => '060000003', 'élève' => '060000004', 'censeur' => '060000005'];

    public function __construct(private AccountService $accounts, private ReportService $reports) {}

    /** @return array<array{string, string, string}> */
    public function create(): array
    {
        return DB::transaction(function () {
            foreach (Account::query()->whereIn('phone', self::PHONES)->get() as $old) {
                $this->accounts->destroy($old, true);
            }

            [$boss] = $this->accounts->register(['phone' => self::PHONES['direction'], 'code' => self::CODE, 'name' => 'Mme Obame', 'school' => ['name' => 'Collège Les Manguiers (démo)', 'city' => 'Libreville']]);
            $me = Staff::query()->where('account_id', $boss->id)->firstOrFail();
            $school = $me->school;
            $t = now()->getTimestampMs();
            $row = fn (array $r) => $r + ['updatedAt' => $t];

            $year = (int) substr($school->year, 0, 4);
            $today = now()->format('Y-m-d');
            $classes = ['k6' => '6e A', 'k5' => '5e A', 'k4' => '4e A', 'k3' => '3e A'];
            $subjects = [ // nom, coefficient, enseignant
                ['Français', 4, 'Mme Mintsa'], ['Mathématiques', 4, 'M. Nguema'], ['Anglais', 2, 'M. Ondo'], ['Histoire-Géographie', 3, 'Mme Bouanga'],
                ['Sciences de la vie et de la Terre', 2, 'M. Mabika'], ['Physique-Chimie', 2, 'Mme Essono'], ['Éducation civique', 1, 'Mme Bouanga'], ['Éducation physique et sportive', 1, 'M. Ndoutoume'],
            ];
            // M. Nguema garde l'identifiant t1 : c'est le compte enseignant de démonstration.
            $staff = ['M. Nguema' => 't1', 'Mme Mintsa' => 't2', 'M. Ondo' => 't3', 'Mme Bouanga' => 't4', 'M. Mabika' => 't5', 'Mme Essono' => 't6', 'M. Ndoutoume' => 't7'];
            $names = [
                ['Mba', 'Aïcha', 'F'], ['Ndong', 'Kevin', 'M'], ['Obiang', 'Grâce', 'F'], ['Moussavou', 'Yann', 'M'], ['Nzé', 'Prisca', 'F'], ['Koumba', 'Junior', 'M'], ['Boussougou', 'Ornella', 'F'], ['Ella', 'Brice', 'M'], ['Mouele', 'Divine', 'F'], ['Biyoghe', 'Marc', 'M'],
                ['Mba', 'Carine', 'F'], ['Ovono', 'Steeve', 'M'], ['Mihindou', 'Laure', 'F'], ['Essono', 'Patrick', 'M'], ['Ngoma', 'Sarah', 'F'], ['Mabika', 'Hugues', 'M'], ['Bekale', 'Nadège', 'F'], ['Tchibinda', 'Loïc', 'M'], ['Allogo', 'Merveille', 'F'], ['Nkoghe', 'Cédric', 'M'],
                ['Makaya', 'Inès', 'F'], ['Ondo', 'Wilfried', 'M'], ['Pambou', 'Estelle', 'F'], ['Minko', 'Arnaud', 'M'], ['Mezui', 'Flore', 'F'], ['Ibinga', 'Serge', 'M'], ['Oyane', 'Clarisse', 'F'], ['Mapangou', 'Axel', 'M'], ['Nguia', 'Belinda', 'F'], ['Eyeghe', 'Thierry', 'M'],
                ['Assoumou', 'Raïssa', 'F'], ['Boulingui', 'Franck', 'M'], ['Ntsame', 'Audrey', 'F'], ['Mounguengui', 'Joël', 'M'], ['Engone', 'Sandra', 'F'], ['Lendoye', 'Rodrigue', 'M'], ['Mavoungou', 'Linda', 'F'], ['Owono', 'Gaël', 'M'], ['Nyangui', 'Vanessa', 'F'], ['Moukagni', 'Didier', 'M'],
            ];
            $classUids = array_keys($classes);
            $classOf = fn (int $i) => $classUids[intdiv($i, 10)];

            $changes = ['classes' => [], 'subjects' => [], 'staff' => [], 'courses' => [], 'lessons' => [], 'students' => [], 'evaluations' => [], 'grades' => [], 'absences' => [], 'remarks' => []];
            foreach ($classUids as $ci => $k) {
                $changes['classes'][] = $row(['uid' => $k, 'name' => $classes[$k], 'position' => $ci + 1]);
            }
            foreach ($staff as $name => $uid) {
                $changes['staff'][] = $row(['uid' => $uid, 'name' => $name, 'phone' => $uid === 't1' ? self::PHONES['enseignant'] : null]);
            }
            $changes['staff'][] = $row(['uid' => 't8', 'name' => 'M. Mouketou', 'role' => 'censeur', 'phone' => self::PHONES['censeur']]);
            foreach ($names as $i => $n) {
                $changes['students'][] = $row(['uid' => 'e'.$i, 'class_uid' => $classOf($i), 'matricule' => sprintf('26-%03d', $i + 1), 'last_name' => $n[0], 'first_name' => $n[1], 'sex' => $n[2],
                    'birth_date' => sprintf('%d-%02d-%02d', $year - 11 - intdiv($i, 10), $i % 12 + 1, $i % 27 + 1), 'birth_place' => ['Libreville', 'Port-Gentil', 'Oyem', 'Franceville', 'Mouila'][$i % 5],
                    // Carine est la sœur d'Aïcha : le même parent, donc un seul code.
                    'parent_name' => $i === 0 || $i === 10 ? 'Papa Mba' : ($i % 2 ? 'M. ' : 'Mme ').$n[0], 'parent_phone' => $i === 0 || $i === 10 ? self::PHONES['parent'] : sprintf('0600001%02d', $i)]);
            }
            foreach ($subjects as $si => [$subject, $coef, $teacher]) {
                $changes['subjects'][] = $row(['uid' => 'm'.$si, 'name' => $subject, 'position' => $si + 1]);
                foreach ($classUids as $ci => $k) {
                    $course = 'c'.$ci.$si;
                    $changes['courses'][] = $row(['uid' => $course, 'class_uid' => $k, 'subject_uid' => 'm'.$si, 'staff_uid' => $staff[$teacher], 'coef' => $coef]);
                    foreach ([['Devoir n° 1', "$year-10-20", 1], ['Composition', "$year-12-08", 2]] as $ei => [$title, $day, $weight]) {
                        $eval = 'v'.$ci.$si.$ei;
                        $changes['evaluations'][] = $row(['uid' => $eval, 'course_uid' => $course, 'term' => 1, 'title' => $title, 'held_on' => $day, 'max' => 20, 'weight' => $weight]);
                        for ($i = $ci * 10; $i < $ci * 10 + 10; $i++) {
                            $missed = ($i + $si * 3 + $ei) % 37 === 36; // quelques absents aux devoirs
                            $level = 8 + $i * 7 % 10 * 0.8; // niveau de l'élève, de 8 à 15
                            $changes['grades'][] = $row(['uid' => $eval.'.e'.$i, 'eval_uid' => $eval, 'student_uid' => 'e'.$i, 'absent' => $missed, 'value' => $missed ? null : round(($level + ($i * 3 + $si * 5 + $ei * 2) % 7 - 2.5) * 2) / 2]);
                        }
                    }
                }
            }

            // Emploi du temps : la rotation évite qu'un enseignant ait deux classes à la même heure.
            $hours = [['07:30', '08:25'], ['08:25', '09:20'], ['09:40', '10:35'], ['10:35', '11:30'], ['11:30', '12:25']];
            foreach ($classUids as $ci => $k) {
                foreach (range(0, 24) as $n) {
                    $changes['lessons'][] = $row(['uid' => 'h'.$ci.'x'.$n, 'course_uid' => 'c'.$ci.(($n + $ci) % 8), 'weekday' => intdiv($n, 5) + 1, 'starts_at' => $hours[$n % 5][0], 'ends_at' => $hours[$n % 5][1], 'room' => 'Salle '.($ci + 1)]);
                }
            }

            // Absences et retards du premier trimestre ; certaines sont justifiées.
            $days = ['10-06', '10-15', '10-22', '11-05', '11-12', '11-19', '11-26', '12-03', '12-10', '12-17'];
            $absence = fn (int $i, string $day, string $slot, string $kind, ?string $reason = null) => $row(['uid' => "$day.$slot.e$i", 'student_uid' => 'e'.$i, 'class_uid' => $classOf($i), 'day' => $day, 'slot' => $slot, 'kind' => $kind, 'justified' => $reason !== null, 'reason' => $reason]);
            foreach (array_keys($names) as $i) {
                for ($n = 0; $n < $i * 3 % 5; $n++) {
                    $day = $year.'-'.$days[($i + $n * 3) % 10];
                    if ($day <= $today) {
                        $changes['absences'][] = $absence($i, $day, $n % 2 ? 'A' : 'M', ($i + $n) % 3 === 0 ? 'retard' : 'absence', $n % 2 ? ['Certificat médical', 'Raison familiale'][$i % 2] : null);
                    }
                }
            }
            array_push($changes['absences'], $absence(0, "$year-11-10", 'M', 'absence', 'Certificat médical'), $absence(0, "$year-11-24", 'A', 'absence'), $absence(0, "$year-12-01", 'M', 'retard'), $absence(0, $today, 'M', 'absence'), $absence(13, $today, 'M', 'retard'));

            $changes['notices'] = [
                $row(['uid' => 'n1', 'kind' => 'info', 'audience' => 'all', 'title' => 'Remise des bulletins', 'body' => 'Les bulletins du 1er trimestre sont disponibles dans l\'application. Les parents peuvent rencontrer les professeurs samedi à 9 h.']),
                $row(['uid' => 'n2', 'kind' => 'devoir', 'audience' => 'class', 'class_uid' => 'k6', 'title' => 'Mathématiques : exercices 4 et 5', 'due_on' => now()->addDays(3)->format('Y-m-d')]),
                $row(['uid' => 'n3', 'kind' => 'info', 'audience' => 'families', 'title' => 'Deuxième tranche', 'body' => 'La 2e tranche de la scolarité est attendue avant le 15 janvier.']),
            ];
            $changes['fees'] = [
                $row(['uid' => 'f1', 'name' => 'Inscription', 'amount' => 50000, 'due_on' => "$year-10-01"]),
                $row(['uid' => 'f2', 'name' => '1re tranche', 'amount' => 100000, 'due_on' => "$year-11-15"]),
                $row(['uid' => 'f3', 'name' => '2e tranche', 'amount' => 100000, 'due_on' => ($year + 1).'-01-15']),
                $row(['uid' => 'f4', 'name' => 'Frais d\'examen', 'class_uid' => 'k3', 'amount' => 15000, 'due_on' => ($year + 1).'-03-01']),
            ];
            $changes['payments'] = [];
            foreach (array_keys($names) as $i) {
                foreach ([[50000, "$year-09-".sprintf('%02d', 10 + $i % 15), true], [[100000, 50000][$i % 4 === 3 ? 1 : 0], "$year-11-".sprintf('%02d', 3 + $i % 12), $i % 5 !== 4], [100000, "$year-12-".sprintf('%02d', 1 + $i % 18), $i % 6 === 1]] as $n => [$amount, $day, $paid]) {
                    if ($paid) {
                        $changes['payments'][] = $row(['uid' => "p$i-$n", 'student_uid' => 'e'.$i, 'amount' => $amount, 'paid_on' => $day, 'method' => ['especes', 'mobile', 'virement'][($i + $n) % 3], 'number' => sprintf('R-DEMO-%03d-%d', $i + 1, $n + 1)]);
                    }
                }
            }
            $sync = app(SyncService::class);
            $result = $sync->sync($school, $me, $changes, 0, null);
            if ($result['rejected'] !== []) {
                throw new RuntimeException('Données de démonstration refusées : '.json_encode($result['rejected']));
            }

            // Appréciations écrites d'après les moyennes, puis bulletins publiés.
            $remarks = [];
            foreach ($classUids as $ci => $k) {
                foreach ($this->reports->compute($school->fresh(), $k, 1) as $r) {
                    $remarks[] = $row(['uid' => '1._.'.$r['uid'], 'student_uid' => $r['uid'], 'term' => 1, 'text' => match (true) {
                        $r['avg'] >= 14 => 'Très bon trimestre. Félicitations du conseil.', $r['avg'] >= 12 => 'Bon travail, il faut continuer.', $r['avg'] >= 10 => 'Résultats corrects. Peut mieux faire.', default => 'Résultats insuffisants. Un travail plus régulier est attendu.',
                    }]);
                    foreach ($r['lines'] as $si => $line) {
                        $remarks[] = $row(['uid' => "1.c$ci$si.".$r['uid'], 'student_uid' => $r['uid'], 'course_uid' => "c$ci$si", 'term' => 1, 'text' => match (true) {
                            $line['avg'] === null => 'Pas de note ce trimestre.', $line['avg'] >= 15 => 'Excellent travail.', $line['avg'] >= 12 => 'Bon trimestre.', $line['avg'] >= 10 => 'Ensemble convenable.', default => 'Des efforts sont attendus.',
                        }]);
                    }
                }
            }
            $sync->sync($school, $me, ['remarks' => $remarks], 0, null);
            foreach ($classUids as $k) {
                $this->reports->publish($school, $k, 1);
            }
            // Un parent a déjà expliqué une absence : la direction doit la vérifier.
            Absence::query()->where('school_id', $school->id)->where('uid', "$year-11-24.A.e0")->update(['parent_reason' => 'Aïcha avait de la fièvre.']);

            $aicha = Student::query()->where('school_id', $school->id)->where('uid', 'e0')->firstOrFail();
            $teacher = Staff::query()->where('school_id', $school->id)->where('uid', 't1')->firstOrFail();
            $censeur = Staff::query()->where('school_id', $school->id)->where('uid', 't8')->firstOrFail();
            foreach ([['enseignant', 'M. Nguema', $teacher->invite_code], ['censeur', 'M. Mouketou', $censeur->invite_code], ['parent', 'Papa Mba', $aicha->parent_code], ['élève', 'Aïcha Mba', $aicha->student_code]] as [$role, $name, $invite]) {
                $this->accounts->register(['phone' => self::PHONES[$role], 'code' => self::CODE, 'name' => $name, 'invite' => $invite]);
            }

            $owner = Staff::query()->where('school_id', $school->id)->where('uid', 'owner')->firstOrFail();

            return [
                ['direction', $owner->name, $owner->invite_code], ['enseignant', $teacher->name, $teacher->invite_code], ['censeur', $censeur->name, $censeur->invite_code],
                ['parent', 'Papa Mba', $aicha->parent_code], ['élève', 'Aïcha Mba', $aicha->student_code],
            ];
        });
    }
}
