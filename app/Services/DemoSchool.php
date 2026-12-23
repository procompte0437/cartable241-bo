<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Staff;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

/** École fictive complète, créée en passant par les mêmes services que l'application. */
class DemoSchool
{
    private const CODE = '241241';

    private const PHONES = ['direction' => '060000001', 'enseignant' => '060000002', 'parent' => '060000003', 'élève' => '060000004'];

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

            $names = [['Mba', 'Aïcha', 'F'], ['Ndong', 'Kevin', 'M'], ['Obiang', 'Grâce', 'F'], ['Moussavou', 'Yann', 'M'], ['Nzé', 'Prisca', 'F'], ['Koumba', 'Junior', 'M'], ['Boussougou', 'Ornella', 'F'], ['Ella', 'Brice', 'M']];
            $changes = [
                'classes' => [$row(['uid' => 'k6', 'name' => '6e A', 'level' => '6e', 'position' => 1]), $row(['uid' => 'k5', 'name' => '5e A', 'level' => '5e', 'position' => 2])],
                'subjects' => [$row(['uid' => 'mfr', 'name' => 'Français', 'position' => 1]), $row(['uid' => 'mma', 'name' => 'Mathématiques', 'position' => 2]), $row(['uid' => 'man', 'name' => 'Anglais', 'position' => 3])],
                'staff' => [$row(['uid' => 't1', 'name' => 'M. Nguema', 'phone' => self::PHONES['enseignant']])],
                'courses' => [
                    $row(['uid' => 'c1', 'class_uid' => 'k6', 'subject_uid' => 'mfr', 'staff_uid' => 'owner', 'coef' => 4]),
                    $row(['uid' => 'c2', 'class_uid' => 'k6', 'subject_uid' => 'mma', 'staff_uid' => 't1', 'coef' => 4]),
                    $row(['uid' => 'c3', 'class_uid' => 'k6', 'subject_uid' => 'man', 'staff_uid' => 'owner', 'coef' => 2]),
                ],
                'students' => array_map(fn ($n, $i) => $row(['uid' => 'e'.$i, 'class_uid' => $i < 7 ? 'k6' : 'k5', 'matricule' => sprintf('26-%03d', $i + 1), 'last_name' => $n[0], 'first_name' => $n[1], 'sex' => $n[2], 'birth_date' => '2015-0'.($i + 1).'-12', 'birth_place' => 'Libreville']), $names, array_keys($names)),
                'evaluations' => [], 'grades' => [],
                'absences' => [$row(['uid' => now()->format('Y-m-d').'.M.e0', 'student_uid' => 'e0', 'class_uid' => 'k6', 'day' => now()->format('Y-m-d'), 'slot' => 'M', 'kind' => 'absence'])],
                'notices' => [
                    $row(['uid' => 'n1', 'kind' => 'info', 'audience' => 'all', 'title' => 'Réunion de rentrée', 'body' => 'Tous les parents sont attendus samedi à 9 h.']),
                    $row(['uid' => 'n2', 'kind' => 'devoir', 'audience' => 'class', 'class_uid' => 'k6', 'title' => 'Mathématiques : exercices 4 et 5', 'due_on' => now()->addDays(3)->format('Y-m-d')]),
                ],
            ];
            foreach (['c1', 'c2', 'c3'] as $ci => $course) {
                foreach (['Devoir 1', 'Composition'] as $ei => $title) {
                    $eval = 'v'.$ci.$ei;
                    $changes['evaluations'][] = $row(['uid' => $eval, 'course_uid' => $course, 'term' => 1, 'title' => $title, 'held_on' => now()->subDays(30 - 10 * $ei)->format('Y-m-d'), 'max' => 20, 'weight' => $ei + 1]);
                    for ($i = 0; $i < 7; $i++) {
                        $changes['grades'][] = $row(['uid' => $eval.'.e'.$i, 'eval_uid' => $eval, 'student_uid' => 'e'.$i, 'value' => 8 + (($i * 5 + $ci * 3 + $ei * 2) % 11)]);
                    }
                }
            }
            app(SyncService::class)->sync($school, $me, $changes, 0, null);
            $this->reports->publish($school, 'k6', 1);

            $aicha = Student::query()->where('school_id', $school->id)->where('uid', 'e0')->firstOrFail();
            $teacher = Staff::query()->where('school_id', $school->id)->where('uid', 't1')->firstOrFail();
            foreach ([['enseignant', 'M. Nguema', $teacher->invite_code], ['parent', 'Papa Mba', $aicha->parent_code], ['élève', 'Aïcha Mba', $aicha->student_code]] as [$role, $name, $invite]) {
                $this->accounts->register(['phone' => self::PHONES[$role], 'code' => self::CODE, 'name' => $name, 'invite' => $invite]);
            }

            return array_map(fn ($role, $phone) => [$role, $phone, self::CODE], array_keys(self::PHONES), self::PHONES);
        });
    }
}
