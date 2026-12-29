<?php

namespace Tests\Feature;

use App\Models\Absence;
use App\Models\Account;
use App\Models\City;
use App\Models\ClassTemplate;
use App\Models\Course;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Province;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AccountService;
use App\Services\ClassTemplateService;
use App\Services\CodeDeliveryService;
use App\Services\StatisticsService;
use Database\Seeders\ClassesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CartableTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private string $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->boss = $this->register('060000001', 'Directrice', ['school' => ['name' => 'École Test', 'city' => 'Oyem']]);
        $this->school = School::query()->firstOrFail();
    }

    private function register(string $phone, string $name, array $with): string
    {
        if (isset($with['school'])) { // école déjà ouverte par sa direction
            return app(AccountService::class)->register(['phone' => $phone, 'name' => $name, 'code' => '241241'] + $with)[1];
        }

        return $this->postJson('/api/app/register', ['phone' => $phone, 'name' => $name, 'code' => '241241', 'code_confirmation' => '241241'] + $with)
            ->assertCreated()->json('token');
    }

    private function sync(string $token, array $changes = [], int $since = 0, ?string $scope = null)
    {
        $t = now()->getTimestampMs();
        $changes = array_map(fn ($rows) => array_map(fn ($r) => $r + ['updatedAt' => $t], $rows), $changes);

        return $this->withToken($token)->postJson("/api/app/schools/{$this->school->id}/sync", ['since' => $since, 'scope' => $scope, 'changes' => $changes]);
    }

    private function api(string $token, string $method, string $path, array $data = [])
    {
        return $this->withToken($token)->json($method, '/api/app'.$path, $data);
    }

    /** 2 classes, 2 matières en 6e (coef 3 et 1), 3 élèves en 6e et 1 en 5e, l'enseignant a les maths de 6e. */
    private function setUpSchool(): string
    {
        $this->sync($this->boss, [
            'classes' => [['uid' => 'k6', 'name' => '6e'], ['uid' => 'k5', 'name' => '5e']],
            'subjects' => [['uid' => 'ma', 'name' => 'Maths', 'position' => 1], ['uid' => 'fr', 'name' => 'Français', 'position' => 2]],
            'staff' => [['uid' => 't1', 'name' => 'M. Prof']],
            'courses' => [
                ['uid' => 'cma', 'class_uid' => 'k6', 'subject_uid' => 'ma', 'staff_uid' => 't1', 'coef' => 3],
                ['uid' => 'cfr', 'class_uid' => 'k6', 'subject_uid' => 'fr', 'staff_uid' => 'owner', 'coef' => 1],
            ],
            'students' => [
                ['uid' => 'a', 'class_uid' => 'k6', 'last_name' => 'Abessole'], ['uid' => 'b', 'class_uid' => 'k6', 'last_name' => 'Biyoghe'],
                ['uid' => 'c', 'class_uid' => 'k6', 'last_name' => 'Coumba'], ['uid' => 'z', 'class_uid' => 'k5', 'last_name' => 'Zue'],
            ],
        ])->assertOk()->assertJsonPath('rejected', []);

        return $this->register('060000002', 'M. Prof', ['invite' => Staff::query()->where('uid', 't1')->value('invite_code')]);
    }

    private function student(string $uid): Student
    {
        return Student::query()->where('uid', $uid)->firstOrFail();
    }

    private function eval(string $uid, string $course, array $grades, array $more = []): array
    {
        return [
            'evaluations' => [$more + ['uid' => $uid, 'course_uid' => $course, 'term' => 1, 'title' => 'Devoir', 'held_on' => '2026-10-10', 'max' => 20, 'weight' => 1]],
            'grades' => collect($grades)->map(fn ($v, $s) => ['uid' => "$uid.$s", 'eval_uid' => $uid, 'student_uid' => $s, 'value' => $v, 'absent' => $v === null])->values()->all(),
        ];
    }

    public function test_an_account_needs_a_school_or_an_invitation(): void
    {
        $base = ['phone' => '060000009', 'name' => 'X', 'code' => '241241', 'code_confirmation' => '241241'];
        $this->postJson('/api/app/register', $base)->assertStatus(422);
        $this->postJson('/api/app/register', $base + ['invite' => 'P22222222'])->assertStatus(422);
        $this->postJson('/api/app/register', $base + ['school' => ['name' => 'E']])->assertStatus(422); // le proviseur ne crée plus son école lui-même
        $this->assertSame(1, Account::query()->count(), 'un échec ne doit laisser aucun compte');
    }

    public function test_a_weak_code_is_accepted(): void
    {
        $this->setUpSchool();
        $this->postJson('/api/app/register', ['phone' => '060000009', 'name' => 'X', 'code' => '1111', 'code_confirmation' => '1111', 'invite' => $this->student('a')->parent_code])->assertStatus(422);
        $this->postJson('/api/app/register', ['phone' => '060000009', 'name' => 'X', 'code' => '111111', 'code_confirmation' => '111111', 'invite' => $this->student('a')->parent_code])->assertCreated();
        $token = $this->postJson('/api/app/login', ['phone' => '060000009', 'code' => '111111'])->assertOk()->json('token');
        $this->api($token, 'POST', '/code', ['current' => '111111', 'code' => '123456', 'code_confirmation' => '123456'])->assertOk();
    }

    public function test_a_parent_can_give_the_codes_of_all_children(): void
    {
        $this->setUpSchool();
        [$a, $b, $z] = array_map(fn ($u) => $this->student($u)->parent_code, ['a', 'b', 'z']);
        $base = ['phone' => '060000003', 'name' => 'Parent', 'code' => '241241', 'code_confirmation' => '241241'];

        // Un seul mauvais code : aucun compte à moitié créé.
        $this->postJson('/api/app/register', $base + ['invites' => [$a, 'P22222222']])->assertStatus(422);
        $this->postJson('/api/app/register', $base + ['invites' => [$a, $this->student('b')->student_code]])->assertStatus(422);
        $this->assertFalse(Account::query()->where('phone', '060000003')->exists());
        $this->assertSame(0, $this->student('a')->parents);

        $token = $this->postJson('/api/app/register', $base + ['invites' => [$a, strtolower($a), $b]])->assertCreated()->json('token');
        $this->assertCount(2, $this->api($token, 'GET', '/family')->json('children'));

        // Un autre enfant, une fois connecté.
        $this->api($token, 'POST', '/join', ['invite' => $z])->assertOk();
        $this->assertCount(3, $this->api($token, 'GET', '/family')->json('children'));
    }

    /** @return array<int, string> les élèves que voit ce parent */
    private function childrenOf(string $token): array
    {
        return collect($this->api($token, 'GET', '/family')->assertOk()->json('children'))->pluck('name')->sort()->values()->all();
    }

    public function test_one_parent_code_opens_all_the_siblings(): void
    {
        $prof = $this->setUpSchool();
        $row = fn (string $uid, string $class, string $name, ?string $phone) => ['uid' => $uid, 'class_uid' => $class, 'last_name' => $name, 'parent_name' => 'Mme Abessole', 'parent_phone' => $phone];
        $this->sync($this->boss, ['students' => [$row('a', 'k6', 'Abessole', '077 12 34 56'), $row('z', 'k5', 'Zue', '+241 77 12 34 56')]])->assertJsonPath('rejected', []);
        $a = $this->student('a')->parent_code;
        $z = $this->student('z')->parent_code;

        $this->postJson('/api/app/invite', ['invite' => $a])->assertOk()->assertJsonPath('children', [['name' => 'Abessole', 'class' => '6e'], ['name' => 'Zue', 'class' => '5e']]);
        $parent = $this->register('060000003', 'Parent', ['invites' => [$a, $z]]);
        $this->assertSame(['Abessole', 'Zue'], $this->childrenOf($parent));
        $this->api($parent, 'POST', '/join', ['invite' => $z])->assertStatus(422);
        $this->assertSame(1, $this->student('z')->parents);

        // Un enfant inscrit plus tard arrive sans nouveau code.
        $this->sync($this->boss, ['students' => [$row('n', 'k5', 'Nouveau', '077123456')]]);
        $this->assertSame(['Abessole', 'Nouveau', 'Zue'], $this->childrenOf($parent));

        // Une ancienne version de l'application ne fait pas perdre le parent.
        $this->sync($this->boss, ['students' => [['uid' => 'n', 'class_uid' => 'k5', 'last_name' => 'Nouveau']]]);
        $this->assertSame('077123456', $this->student('n')->parent_phone);

        // Seules la direction et le censeur voient le numéro du parent.
        $this->assertArrayNotHasKey('parent_phone', $this->sync($prof)->json('rows.students.0'));
    }

    public function test_a_parent_code_fills_the_registration_form(): void
    {
        $this->setUpSchool();
        $this->sync($this->boss, ['students' => [['uid' => 'a', 'class_uid' => 'k6', 'last_name' => 'Abessole', 'parent_name' => 'Mme Abessole', 'parent_phone' => '+241 77 12 34 56']]]);
        $student = $this->student('a');
        $invite = fn (string $code) => $this->postJson('/api/app/invite', ['invite' => $code])->assertOk()->json('parent');

        $this->assertSame(['name' => 'Mme Abessole', 'phone' => '077123456'], $invite($student->parent_code));
        $this->assertNull($invite($student->student_code), 'l\'élève ne reçoit pas le numéro de son parent');
        $this->assertNull($invite($this->student('b')->parent_code), 'parent non renseigné');

        // L'autre parent s'inscrit après : il écrit ses propres informations.
        $this->register('077123456', 'Mme Abessole', ['invite' => $student->parent_code]);
        $this->assertNull($invite($student->parent_code));
    }

    public function test_correcting_the_parent_phone_removes_the_access_given_by_mistake(): void
    {
        $this->setUpSchool();
        $row = fn (string $uid, string $name, ?string $phone) => ['uid' => $uid, 'class_uid' => 'k6', 'last_name' => $name, 'parent_phone' => $phone];
        $this->sync($this->boss, ['students' => [$row('a', 'Abessole', '077123456'), $row('b', 'Biyoghe', '077123456'), $row('c', 'Coumba', '077123456')]]);
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $this->assertCount(3, $this->childrenOf($parent));

        $this->travel(1)->minutes();
        $this->sync($this->boss, ['students' => [$row('b', 'Biyoghe', '066998877')]]);
        $this->assertSame(['Abessole', 'Coumba'], $this->childrenOf($parent));
        $this->assertSame(0, $this->student('b')->parents);

        // L'enfant dont il avait le code quitte l'école : le parent garde les autres.
        $this->travel(1)->minutes();
        $this->sync($this->boss, ['students' => [$row('a', 'Abessole', '077123456') + ['deleted' => true]]]);
        $this->assertSame(['Coumba'], $this->childrenOf($parent));
        $this->assertNull($this->student('a')->parent_phone);
    }

    public function test_renewing_codes_cuts_the_parent_from_the_whole_family(): void
    {
        $this->setUpSchool();
        $this->sync($this->boss, ['students' => [['uid' => 'a', 'class_uid' => 'k6', 'last_name' => 'A', 'parent_phone' => '077123456'], ['uid' => 'b', 'class_uid' => 'k6', 'last_name' => 'B', 'parent_phone' => '077123456']]]);
        $old = $this->student('b')->parent_code;
        $parent = $this->register('060000003', 'Parent', ['invite' => $old]);
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}/students/a/codes")->assertOk();
        $this->assertSame([], $this->childrenOf($parent));
        $this->postJson('/api/app/invite', ['invite' => $old])->assertStatus(422);
    }

    public function test_the_same_parent_phone_never_links_two_schools(): void
    {
        $this->setUpSchool();
        $this->sync($this->boss, ['students' => [['uid' => 'a', 'class_uid' => 'k6', 'last_name' => 'Abessole', 'parent_phone' => '077123456']]]);
        $other = $this->school->replicate();
        $other->forceFill(['name' => 'Autre école'])->save();
        Student::query()->create(['school_id' => $other->id, 'uid' => 'x', 'last_name' => 'Ailleurs', 'parent_phone' => '077123456', 'parent_key' => '77123456', 'parent_code' => 'PAAAAAAAA', 'client_updated_at' => 1, 'rev' => 1]);
        $this->assertSame(['Ailleurs'], $this->childrenOf($this->register('060000003', 'Parent', ['invite' => 'PAAAAAAAA'])));
    }

    public function test_login_is_locked_after_repeated_failures(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->postJson('/api/app/login', ['phone' => '060000001', 'code' => '000000'])->assertStatus(422);
        }
        $this->postJson('/api/app/login', ['phone' => '06 00 00 001', 'code' => '241241'])->assertStatus(422)->assertJsonFragment(['message' => 'Trop d\'essais. Réessayez dans 15 min.']);
    }

    public function test_a_teacher_only_sees_and_writes_his_courses(): void
    {
        $prof = $this->setUpSchool();
        $this->sync($this->boss, $this->eval('vfr', 'cfr', ['a' => 12]))->assertJsonPath('rejected', []);

        $res = $this->sync($prof, $this->eval('vma', 'cma', ['a' => 15]))->assertOk()->assertJsonPath('rejected', []);
        $this->assertEqualsCanonicalizing(['a', 'b', 'c'], array_column($res->json('rows.students'), 'uid'));
        $this->assertArrayNotHasKey('parent_code', $res->json('rows.students.0'));
        $this->assertSame(['cma'], array_column($res->json('rows.courses'), 'uid'));
        $this->assertSame(['vma.a'], array_column($res->json('rows.grades'), 'uid'));

        $refused = $this->sync($prof, [
            'students' => [['uid' => 'a', 'class_uid' => 'k6', 'last_name' => 'Pirate']],
            'staff' => [['uid' => 't1', 'name' => 'M. Prof', 'role' => 'direction']],
            'courses' => [['uid' => 'cfr', 'class_uid' => 'k6', 'subject_uid' => 'fr', 'staff_uid' => 't1']],
            'evaluations' => [['uid' => 'vfr', 'course_uid' => 'cma', 'term' => 1, 'title' => 'volée']],
            'grades' => [
                ['uid' => 'vfr.a', 'eval_uid' => 'vfr', 'student_uid' => 'a', 'value' => 20],
                ['uid' => 'vma.z', 'eval_uid' => 'vma', 'student_uid' => 'z', 'value' => 20],
                ['uid' => 'vma.b', 'eval_uid' => 'vma', 'student_uid' => 'b', 'value' => 25],
            ],
        ])->json('rejected');
        $this->assertCount(7, $refused);
        $this->assertSame(12.0, Grade::query()->where('uid', 'vfr.a')->first()->value);
        $this->assertSame('Abessole', $this->student('a')->last_name);

        foreach ([['POST', "/schools/{$this->school->id}", ['name' => 'x', 'year' => '2026-2027', 'terms' => 3]], ['POST', "/schools/{$this->school->id}/reports", ['class' => 'k6', 'term' => 1, 'action' => 'preview']], ['POST', "/schools/{$this->school->id}/students/a/codes", []]] as [$m, $p, $d]) {
            $this->api($prof, $m, $p, $d)->assertForbidden();
        }
    }

    public function test_the_phone_restarts_from_scratch_when_a_teacher_scope_changes(): void
    {
        $prof = $this->setUpSchool();
        $first = $this->sync($prof);
        $again = $this->sync($prof, [], $first->json('cursor'), $first->json('scope'));
        $this->assertFalse($again->json('reset'));
        $this->assertSame([], $again->json('rows.students'));

        $this->sync($this->boss, ['courses' => [['uid' => 'c5', 'class_uid' => 'k5', 'subject_uid' => 'ma', 'staff_uid' => 't1', 'coef' => 1]]]);
        $changed = $this->sync($prof, [], $first->json('cursor'), $first->json('scope'));
        $this->assertTrue($changed->json('reset'));
        $this->assertContains('z', array_column($changed->json('rows.students'), 'uid'));
    }

    public function test_the_latest_change_wins_and_the_loser_gets_the_server_version(): void
    {
        $this->setUpSchool();
        $res = $this->sync($this->boss, ['classes' => [['uid' => 'k6', 'name' => 'Vieux nom', 'updatedAt' => 1000]]], 9999);
        $this->assertSame('6e', $res->json('rows.classes.0.name'));
    }

    public function test_reports_are_weighted_ranked_and_frozen(): void
    {
        $this->setUpSchool();
        // Maths : a = (10×1 + 16×2)/3 = 14 ; b = 14 (absent au 2e) ; c = aucune note
        $this->sync($this->boss, $this->eval('v1', 'cma', ['a' => 10, 'b' => 14, 'c' => null]));
        $this->sync($this->boss, $this->eval('v2', 'cma', ['a' => 8, 'b' => null], ['max' => 10, 'weight' => 2]));
        $this->sync($this->boss, $this->eval('v3', 'cfr', ['a' => 10, 'b' => 10, 'c' => 9]));

        $path = "/schools/{$this->school->id}/reports";
        $r = collect($this->api($this->boss, 'POST', $path, ['class' => 'k6', 'term' => 1, 'action' => 'preview'])->assertOk()->json('reports'))->keyBy('uid');
        $this->assertEquals(14, $r['a']['lines'][0]['avg']);
        $this->assertEquals(13, $r['a']['avg']); // (14×3 + 10×1) / 4
        $this->assertEquals(9, $r['c']['avg'], 'une matière sans note ne compte pas comme zéro');
        $this->assertSame([1, 1, 3], [$r['a']['rank'], $r['b']['rank'], $r['c']['rank']]);
        $this->assertSame('Assez bien', $r['a']['mention']);

        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $this->assertSame([], $this->api($parent, 'GET', '/family')->json('children.0.reports'));
        $this->api($this->boss, 'POST', $path, ['class' => 'k6', 'term' => 1, 'action' => 'publish'])->assertJsonPath('published', 3);
        $this->travel(1)->minutes();
        $this->sync($this->boss, $this->eval('v3', 'cfr', ['a' => 20]));
        $this->assertEquals(13, $this->api($parent, 'GET', '/family')->json('children.0.reports.0.avg'));
        $this->api($this->boss, 'POST', $path, ['class' => 'k6', 'term' => 1, 'action' => 'unpublish'])->assertOk();
        $this->assertSame([], $this->api($parent, 'GET', '/family')->json('children.0.reports'));
    }

    public function test_the_annual_average_is_added_on_the_last_term(): void
    {
        $this->setUpSchool();
        foreach ([1 => 10, 2 => 12, 3 => 17] as $term => $v) {
            $this->sync($this->boss, $this->eval("v$term", 'cma', ['a' => $v], ['term' => $term]));
        }
        $preview = fn (int $t) => $this->api($this->boss, 'POST', "/schools/{$this->school->id}/reports", ['class' => 'k6', 'term' => $t, 'action' => 'preview'])->json('reports.0.annual');
        $this->assertNull($preview(1));
        $this->assertEquals(13, $preview(3));
    }

    public function test_a_family_only_sees_its_child(): void
    {
        $prof = $this->setUpSchool();
        $this->sync($this->boss, $this->eval('vma', 'cma', ['a' => 15, 'b' => 7]) + [
            'absences' => [['uid' => '2026-10-12.M.a', 'student_uid' => 'a', 'class_uid' => 'k6', 'day' => '2026-10-12', 'slot' => 'M', 'kind' => 'absence'], ['uid' => '2026-10-12.M.b', 'student_uid' => 'b', 'class_uid' => 'k6', 'day' => '2026-10-12', 'slot' => 'M', 'kind' => 'absence']],
            'notices' => [['uid' => 'n1', 'title' => 'Tous', 'audience' => 'all'], ['uid' => 'n2', 'title' => 'Profs', 'audience' => 'staff'], ['uid' => 'n3', 'title' => '5e', 'audience' => 'class', 'class_uid' => 'k5']],
        ])->assertJsonPath('rejected', []);
        $parent = $this->register('060000003', 'Parent', ['invite' => strtolower($this->student('a')->parent_code)]);

        $res = $this->api($parent, 'GET', '/family')->assertOk()->assertJsonCount(1, 'children');
        $child = $res->json('children.0');
        $this->assertEquals([15], array_column($child['evaluations'], 'value'));
        $this->assertSame(['Tous'], array_column($child['notices'], 'title'));
        $this->assertCount(1, $child['absences']);
        $this->assertStringNotContainsString('Biyoghe', $res->getContent());

        $a = $this->student('a')->id;
        $b = $this->student('b')->id;
        $this->api($parent, 'POST', "/family/$a/absences/{$child['absences'][0]['id']}", ['reason' => 'Fièvre'])->assertOk()->assertJsonPath('children.0.absences.0.parent_reason', 'Fièvre')->assertJsonPath('children.0.absences.0.justified', false);
        $this->api($parent, 'GET', "/family/$b/photo")->assertNotFound();
        $this->api($parent, 'DELETE', "/family/$b")->assertNotFound();
        $this->sync($parent)->assertForbidden();

        // L'enseignant peut corriger l'absence mais pas la justifier.
        $this->sync($prof, ['absences' => [['uid' => '2026-10-12.M.a', 'student_uid' => 'a', 'class_uid' => 'k6', 'day' => '2026-10-12', 'slot' => 'M', 'kind' => 'retard', 'justified' => true]]])->assertJsonPath('rejected', []);
        $this->api($parent, 'GET', '/family')->assertJsonPath('children.0.absences.0.kind', 'retard')->assertJsonPath('children.0.absences.0.justified', false);
    }

    public function test_renewing_codes_cuts_the_old_access(): void
    {
        $prof = $this->setUpSchool();
        $code = $this->student('a')->parent_code;
        $parent = $this->register('060000003', 'Parent', ['invite' => $code]);
        $this->assertSame(1, $this->student('a')->parents);
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}/students/a/codes")->assertOk();
        $this->api($parent, 'GET', '/family')->assertJsonCount(0, 'children');
        $this->api($parent, 'POST', '/join', ['invite' => $code])->assertStatus(422);

        $this->sync($prof)->assertOk();
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}/staff/t1/codes")->assertOk();
        $this->sync($prof)->assertForbidden();
    }

    public function test_expired_schools_stop_but_families_keep_reading(): void
    {
        $this->setUpSchool();
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $this->travel(91)->days();
        $this->sync($this->boss)->assertForbidden();
        $this->api($parent, 'GET', '/family')->assertOk()->assertJsonCount(1, 'children');
        $this->school->update(['blocked' => true]);
        $this->api($parent, 'GET', '/family')->assertJsonCount(0, 'children');
    }

    public function test_deleting_the_owner_requires_accepting_to_delete_the_school(): void
    {
        $this->setUpSchool();
        $this->api($this->boss, 'POST', '/account/delete', ['code' => '241241'])->assertStatus(422);
        $this->assertSame(1, School::query()->count());
        $this->api($this->boss, 'POST', '/account/delete', ['code' => '241241', 'with_schools' => true])->assertOk();
        $this->assertSame(0, School::query()->count() + Student::query()->count() + Staff::query()->count());
    }

    public function test_back_office_pages_open_and_renew(): void
    {
        $this->setUpSchool();
        $this->get('/gestion')->assertRedirect('/gestion/connexion');
        $this->actingAs(User::factory()->create());
        $account = Account::query()->first();
        foreach (['', '/ecoles', '/ecoles?q=test&statut=essai', "/ecoles/{$this->school->id}", '/comptes', "/comptes/{$account->id}", '/reglages'] as $p) {
            $this->get('/gestion'.$p)->assertOk()->assertDontSee('Ardoise');
        }
        $this->post("/gestion/ecoles/{$this->school->id}/renouveler", ['days' => 365])->assertSessionHas('ok');
        $this->assertSame('abonne', $this->school->refresh()->status());
        $this->post("/gestion/comptes/{$account->id}/code")->assertSessionHas('newCode');
    }

    public function test_the_console_searches_and_filters(): void
    {
        $this->setUpSchool();
        $this->seed();
        $this->actingAs(User::factory()->create());
        $names = fn (string $query) => collect($this->get('/gestion/ecoles?'.$query)->assertOk()->viewData('schools')->items())->pluck('name');

        foreach (['lycee national leon', 'LEON lycée', 'mba national libreville'] as $q) {
            $this->assertContains('Lycée National Léon Mba', $names('q='.urlencode($q)), $q);
        }
        $this->assertCount(0, $names('q='.urlencode('%').'zzz'));
        $hits = $names('q='.urlencode('lycée n'))->map(fn ($n) => preg_match('/-n/', Str::slug($n)));
        $this->assertSame(1, $hits->first());
        $this->assertSame($hits->sortDesc()->values()->all(), $hits->all()); // le nom passe avant la ville
        $this->assertSame([$this->school->name], $names('eleves=avec')->all());
        $this->assertNotContains($this->school->name, $names('eleves=sans&q='.urlencode($this->school->name)));
        $this->assertSame($names('tri=nom')->all(), $names('tri=nom')->sortBy(fn ($n) => Str::slug($n))->values()->all());
        foreach (['fin', 'synchro', 'eleves'] as $sort) {
            $this->assertSame($this->school->name, $names('tri='.$sort)->first(), $sort);
        }

        $boss = Account::query()->findOrFail($this->school->owner_id);
        $boss->update(['name' => 'Hélène Obiang', 'phone' => '060000077']);
        $found = fn (string $query) => $this->get('/gestion/comptes?'.$query)->assertOk()->viewData('accounts')->pluck('id')->all();
        foreach (['helene', 'obiang hélène', '060 00 00 77', '+241 60 00 00 77', '0077'] as $q) {
            $this->assertSame([$boss->id], $found('q='.urlencode($q)), $q);
        }
        $this->assertContains($boss->id, $found('role=direction&etat=actif'));
        $this->assertNotContains($boss->id, $found('role=famille'));
        $this->assertNotContains($boss->id, $found('role=aucun'));
        $this->assertSame([], $found('etat=suspendu'));
        $boss->update(['blocked' => true]);
        $this->assertSame([$boss->id], $found('etat=suspendu'));
    }

    public function test_the_console_opens_closes_edits_and_deletes_schools(): void
    {
        $this->setUpSchool();
        $this->seed();
        $this->actingAs(User::factory()->create());
        $url = "/gestion/ecoles/{$this->school->id}";
        $taken = fn (int $id) => collect($this->getJson('/api/app/places/schools')->json('schools'))->firstWhere('id', $id)['taken'];
        foreach (['', '/ecoles', '/comptes'] as $tab) {
            $this->get('/gestion/referentiels'.$tab)->assertOk()->assertSeeInOrder(['Provinces', 'Comptes', 'Écoles']);
        }

        $this->post("$url/ouverture", ['open' => 0])->assertSessionHas('ok');
        $this->assertFalse($taken($this->school->id), 'elle reste dans la liste, fermée');
        $this->getJson("/api/app/places/schools/{$this->school->id}/classes")->assertStatus(422);
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}/sync")->assertForbidden();
        $this->get('/gestion/ecoles?statut=bloque')->assertOk()->assertSee($this->school->name)->assertSee('Fermée');
        $this->post("$url/ouverture", ['open' => 1])->assertSessionHas('ok');
        $this->assertTrue($taken($this->school->id));

        $city = City::query()->where('name', 'Oyem')->firstOrFail();
        $entry = School::query()->where('name', 'Lycée National Léon Mba')->firstOrFail();
        $this->put($url, ['name' => 'lycee national leon mba', 'city_id' => $entry->city_id])->assertSessionHasErrors('name');
        $this->put($url, ['name' => 'École Corrigée', 'city_id' => $city->id, 'phone' => '011000000'])->assertSessionHas('ok');
        $this->assertSame(['École Corrigée', 'Oyem', '011000000'], array_values($this->school->refresh()->only(['name', 'city', 'phone'])));
        $this->put("/gestion/ecoles/{$entry->id}", ['name' => 'Lycée Léon Mba', 'city_id' => $entry->city_id])->assertSessionHas('ok');
        $this->assertTrue($entry->refresh()->inDirectory(), 'la corriger ne l\'ouvre pas');

        $this->delete($url)->assertSessionHas('error'); // elle a des élèves
        $this->assertModelExists($this->school);
        $this->delete("/gestion/ecoles/{$entry->id}")->assertSessionHas('ok');
        $this->assertModelMissing($entry);

        $this->post('/gestion/ecoles', ['name' => 'École Sans Chef', 'city_id' => $city->id, 'head' => 'Mme X'])->assertSessionHasErrors('phone');
        $this->post('/gestion/ecoles', ['name' => 'École Sans Chef', 'city_id' => $city->id])->assertSessionHas('ok');
        $new = School::query()->where('name', 'École Sans Chef')->firstOrFail();
        $this->assertFalse($taken($new->id));
        $this->get('/gestion/comptes/nouveau?ecole='.$new->id)->assertRedirect("/gestion/ecoles/{$new->id}");
        $this->get('/gestion/comptes/nouveau?ecole='.$this->school->id)->assertRedirect("$url/codes");
        $this->post("/gestion/ecoles/{$new->id}/proviseur", ['head' => 'Mme X', 'phone' => '060000071'])->assertSessionHas('ok');
        $this->assertTrue($taken($new->id));
    }

    public function test_the_console_manages_classes_subjects_and_courses(): void
    {
        $this->setUpSchool();
        $this->actingAs(User::factory()->create());
        $url = "/gestion/ecoles/{$this->school->id}/donnees";
        $phone = $this->sync($this->boss);
        $synced = $this->school->refresh()->last_sync_at;
        $this->travel(5)->minutes();

        $this->post("$url/classes", ['name' => '6ème'])->assertSessionHas('error'); // « 6e » existe
        $this->post("$url/classes", ['name' => '4e B'])->assertSessionHas('ok');
        $class = SchoolClass::query()->where('name', '4e B')->firstOrFail();
        $this->assertNotNull($class->grades_code);
        $this->put("$url/classes/{$class->uid}", ['name' => '4e C'])->assertSessionHas('ok');
        $this->post("$url/matieres", ['name' => 'Anglais'])->assertSessionHas('ok');
        $english = Subject::query()->where('name', 'Anglais')->firstOrFail();
        $course = ['class_uid' => $class->uid, 'subject_uid' => $english->uid, 'staff_uid' => 't1', 'coef' => '2,5'];
        $this->post("$url/cours", $course)->assertSessionHas('ok');
        $this->post("$url/cours", $course)->assertSessionHas('error'); // déjà dans la classe
        $this->get("$url/cours?classe={$class->uid}")->assertOk()->assertSee('Anglais')->assertSee('M. Prof')->assertSee('2,5');

        $rows = $this->sync($this->boss, [], $phone->json('cursor'), 'direction')->json('rows');
        $this->assertContains('4e C', array_column($rows['classes'], 'name'), 'le téléphone reçoit la classe');
        $this->assertSame([2.5], array_column($rows['courses'], 'coef'));
        $this->assertTrue($synced->lt($this->school->refresh()->last_sync_at), 'seul un téléphone compte comme synchronisation');

        $this->delete("$url/matieres/{$english->uid}")->assertSessionHas('error'); // enseignée en 4e C
        $this->delete("$url/classes/k6")->assertSessionHas('error'); // elle a des élèves
        $this->delete("$url/classes/{$class->uid}")->assertSessionHas('ok');
        $this->assertTrue($class->refresh()->deleted);
        $this->delete("$url/matieres/{$english->uid}")->assertSessionHas('ok');
        $this->sync($this->boss, $this->eval('v1', 'cma', ['a' => 12]))->assertJsonPath('rejected', []);
        $this->delete("$url/cours/cma")->assertSessionHas('error'); // elle a des notes
        $this->get("$url/inconnu")->assertNotFound();
        $this->put("$url/classes/inconnue", ['name' => 'X'])->assertNotFound();
    }

    public function test_a_school_opens_with_the_classes_of_its_type(): void
    {
        $city = City::query()->create(['name' => 'Oyem', 'province_id' => Province::query()->create(['name' => 'Woleu-Ntem'])->id]);
        $this->actingAs(User::factory()->create());
        $open = function (string $name, array $more = []) use ($city): School {
            $this->post('/gestion/ecoles', $more + ['name' => $name, 'city_id' => $city->id, 'head' => 'M. Obiang', 'phone' => '060000070'])->assertSessionHas('ok');

            return School::query()->where('name', $name)->firstOrFail();
        };
        $names = fn (School $s): array => $s->classes()->orderBy('position')->pluck('name')->all();

        $college = $names($open('CES de Ntoum'));
        $this->assertCount(16, $college);
        $this->assertSame(['6e A', '6e B', '6e C', '6e D', '5e A', '3e D'], [...array_slice($college, 0, 5), end($college)]);
        $lycee = $names($open('Lycée Neuf'));
        $this->assertSame([...$college, ...collect(['2nde S', '2nde LE', '1ère S', '1ère B', '1ère A1', '1ère A2'])->flatMap(fn (string $l) => ["$l A", "$l B", "$l C", "$l D"])->all(), 'Tle A1', 'Tle A2', 'Tle B', 'Tle C', 'Tle D'], $lycee);
        $this->assertSame([], $names($open('École Primaire')));
        $this->assertSame($college, $names($open('Institution Neuve', ['type' => 'college'])), 'le type choisi passe avant le nom');

        // École ouverte avant : l'admin coche ce qui lui manque, le tout est rangé par niveau.
        $this->setUpSchool();
        $url = "/gestion/ecoles/{$this->school->id}";
        $this->get("$url/donnees/classes")->assertOk()->assertSee('Classes proposées')->assertSee('Tle D');
        $ids = ClassTemplate::query()->whereIn('name', ['Tle D', '6e A', '5e B'])->pluck('id')->all();
        $this->post("$url/classes-proposees", ['classes' => $ids])->assertSessionHas('ok');
        $this->post("$url/classes-proposees", ['classes' => $ids])->assertSessionHas('ok'); // pas deux fois
        $this->assertSame(['6e', '6e A', '5e', '5e B', 'Tle D'], $names($this->school));
        $this->assertContains('Tle D', array_column($this->sync($this->boss)->json('rows.classes'), 'name'));
    }

    public function test_changing_the_classes_of_a_school_never_touches_another(): void
    {
        $city = City::query()->create(['name' => 'Oyem', 'province_id' => Province::query()->create(['name' => 'Woleu-Ntem'])->id]);
        $this->actingAs(User::factory()->create());
        [$one, $two] = array_map(function (string $name, string $phone) use ($city): School {
            $this->post('/gestion/ecoles', ['name' => $name, 'city_id' => $city->id, 'head' => 'M. Obiang', 'phone' => $phone])->assertSessionHas('ok');

            return School::query()->where('name', $name)->firstOrFail();
        }, ['Lycée Un', 'Lycée Deux'], ['060000071', '060000072']);
        $rows = fn (School $s): array => $s->classes()->orderBy('uid')->get(['uid', 'name', 'position', 'rev'])->toArray();
        $names = fn (School $s): array => $s->classes()->orderBy('position')->pluck('name')->all();
        $uid = fn (School $s, string $name): string => $s->classes()->where('name', $name)->value('uid');
        $before = $rows($two);
        $this->assertNotSame($uid($one, '6e A'), $uid($two, '6e A'));

        // Renommer, supprimer, ajouter dans la première école.
        $url = "/gestion/ecoles/{$one->id}/donnees/classes";
        $this->put("$url/".$uid($one, '6e A'), ['name' => '6e Rouge'])->assertSessionHas('ok');
        $this->delete("$url/".$uid($one, '6e B'))->assertSessionHas('ok');
        $this->post($url, ['name' => '6e E'])->assertSessionHas('ok');
        $this->put("/gestion/ecoles/{$one->id}/donnees/classes/".$uid($two, '6e A'), ['name' => 'Intrus'])->assertNotFound();
        $this->assertSame(['6e C', '6e D', '6e E', '6e Rouge'], array_slice($names($one), 0, 4));
        $this->assertSame($before, $rows($two));

        // La liste proposée non plus ne change pas les écoles déjà ouvertes, ni le seeder rejoué.
        $mine = $rows($one);
        $level = Level::query()->where('name', '5e')->firstOrFail();
        $this->put("/gestion/niveaux/{$level->id}", ['name' => 'Cinquième', 'cycle' => 'college', 'position' => 2])->assertSessionHas('ok');
        $this->delete('/gestion/niveaux/'.Level::query()->where('name', '4e')->value('id'))->assertSessionHas('ok');
        $this->seed(ClassesSeeder::class);
        $this->assertSame([$mine, $before], [$rows($one), $rows($two)]);

        // Une école qui supprime toutes ses classes ne les voit pas revenir.
        foreach ($one->classes()->pluck('uid') as $class) {
            $this->delete("$url/$class")->assertSessionHas('ok');
        }
        $this->seed(ClassesSeeder::class);
        $this->assertSame([[], $before], [$rows($one), $rows($two)]);
    }

    public function test_the_classes_seeder_completes_open_schools_once(): void
    {
        $school = fn (string $name, int $rev = 1): School => School::query()->create(['name' => $name, 'rev' => $rev, 'year' => AccountService::currentYear(), 'trial_started_at' => now()]);
        [$empty, $first, $used, $own, $closed] = [$school('CES Vide'), $school('Lycée Ouvert'), $school('Lycée Utilisé'), $school('Lycée Arrangé'), $school('Lycée du Répertoire', 0)];
        $list = ClassTemplate::query()->with('level')->get()->filter(fn (ClassTemplate $c) => $c->level->cycle === 'college' || $c->name === $c->level->name)->pluck('id')->all();
        app(ClassTemplateService::class)->add($first, $list);
        app(ClassTemplateService::class)->add($used, $list);
        app(ClassTemplateService::class)->add($own, ClassTemplate::query()->whereIn('name', ['2nde S', 'Tle D'])->pluck('id')->all());
        $this->assertSame(27, $first->classes()->count());
        Student::query()->create(['school_id' => $used->id, 'uid' => 'e1', 'class_uid' => $used->classes()->where('name', '2nde S')->value('uid'), 'last_name' => 'Obiang', 'first_name' => 'Luc', 'client_updated_at' => 1, 'rev' => 1]);
        ClassTemplate::query()->where('name', '1ère B D')->update(['automatic' => false]);
        ClassTemplate::query()->where('name', '6e D')->delete();

        foreach ([1, 2] as $run) {
            $this->seed(ClassesSeeder::class);
            $this->assertSame([16, 44, 45, 2, 0], array_map(fn (School $s) => $s->classes()->count(), [$empty, $first, $used, $own, $closed]), "passage $run");
        }
        $this->assertSame(1, ClassTemplate::query()->where('name', '6e D')->count());
        $this->assertFalse(ClassTemplate::query()->where('name', '1ère B D')->firstOrFail()->automatic, 'le réglage de l\'admin est gardé');
    }

    public function test_the_console_manages_levels_and_proposed_classes(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/gestion/referentiels/classes')->assertOk()->assertSee('2nde LE')->assertSee('6e D');
        $sixth = Level::query()->where('name', '6e')->firstOrFail();

        $this->post("/gestion/niveaux/{$sixth->id}/classes", ['name' => '6ème A'])->assertSessionHasErrors('name');
        $this->post("/gestion/niveaux/{$sixth->id}/classes", ['name' => '6e E', 'automatic' => 1])->assertSessionHas('ok');
        $added = ClassTemplate::query()->where('name', '6e E')->firstOrFail();
        $this->put("/gestion/classes-proposees/{$added->id}", ['name' => '6e F'])->assertSessionHas('ok');
        $this->assertSame(['6e F', false], array_values($added->refresh()->only(['name', 'automatic'])));
        $this->delete("/gestion/classes-proposees/{$added->id}")->assertSessionHas('ok');
        $this->assertModelMissing($added);

        $this->post('/gestion/niveaux', ['name' => '2nde', 'cycle' => 'primaire'])->assertSessionHasErrors('cycle');
        $this->post('/gestion/niveaux', ['name' => 'Tle E', 'cycle' => 'lycee'])->assertSessionHas('ok');
        $level = Level::query()->where('name', 'Tle E')->firstOrFail();
        $this->put("/gestion/niveaux/{$sixth->id}", ['name' => 'Sixième', 'cycle' => 'college', 'position' => 1])->assertSessionHas('ok');
        $this->assertSame(['Sixième A', 'Sixième B', 'Sixième C', 'Sixième D'], $sixth->classes()->orderBy('name')->pluck('name')->all());
        $this->delete("/gestion/niveaux/{$level->id}")->assertSessionHas('ok');
        $this->assertModelMissing($level);
    }

    public function test_the_console_disables_staff_and_separates_teachers(): void
    {
        $prof = $this->setUpSchool();
        $this->actingAs(User::factory()->create());
        $url = "/gestion/ecoles/{$this->school->id}";
        $this->get("$url/donnees/personnel?groupe=enseignants")->assertOk()->assertSee('Modifier M. Prof')->assertDontSee('Désactiver '.$this->school->head);
        $this->get("$url/donnees/personnel?groupe=administration")->assertOk()->assertSee('Désactiver '.$this->school->head)->assertDontSee('Modifier M. Prof');
        $code = Staff::query()->where('uid', 't1')->value('invite_code');
        $courses = Course::query()->where('staff_uid', 't1')->count();
        $this->sync($prof)->assertOk();

        $this->put("$url/personnel/t1/acces", ['disabled' => 1])->assertSessionHas('ok');
        $this->sync($prof)->assertForbidden()->assertJsonPath('account.spaces', []);
        $this->postJson('/api/app/invite', ['invite' => $code])->assertStatus(422);
        $this->postJson('/api/app/enter', ['code' => $code])->assertStatus(422);
        $this->assertTrue(collect($this->sync($this->boss)->json('rows.staff'))->firstWhere('uid', 't1')['disabled']);
        $this->get("$url/codes")->assertOk()->assertSee('Désactivé');
        $this->get("$url/donnees/personnel")->assertOk()->assertSee('Réactiver');
        $this->sync($this->boss, ['staff' => [['uid' => 't1', 'name' => 'M. Prof', 'role' => 'teacher', 'disabled' => false]]])->assertOk();
        $this->assertTrue(Staff::query()->where('uid', 't1')->firstOrFail()->disabled, 'seule l\'administration réactive');

        $this->put("$url/personnel/t1/acces", ['disabled' => 0])->assertSessionHas('ok');
        $this->assertSame([$code, $courses], [Staff::query()->where('uid', 't1')->value('invite_code'), Course::query()->where('staff_uid', 't1')->count()]);
        $this->sync($prof)->assertOk();
        $this->postJson('/api/app/enter', ['code' => $code])->assertOk();
    }

    public function test_the_console_manages_students_and_staff(): void
    {
        $this->setUpSchool();
        $this->actingAs(User::factory()->create());
        $url = "/gestion/ecoles/{$this->school->id}/donnees";
        $aicha = ['last_name' => 'Mba', 'first_name' => 'Aïcha', 'class_uid' => 'k6', 'sex' => 'F', 'birth_date' => '2014-03-12', 'parent_name' => 'Mme Mba', 'parent_phone' => '077 12 34 56'];

        $this->post("$url/eleves", $aicha)->assertSessionHas('ok');
        $this->post("$url/eleves", $aicha)->assertSessionHas('error'); // déjà inscrite dans cette classe
        $this->post("$url/eleves", ['last_name' => 'Mba', 'first_name' => 'Junior', 'class_uid' => 'k5', 'parent_phone' => '+24177123456'])->assertSessionHas('ok');
        [$first, $second] = Student::query()->where('last_name', 'Mba')->orderBy('id')->get()->all();
        $this->assertNotNull($first->student_code);
        $this->assertSame('Mme Mba', $second->parent_name, 'le parent déjà connu est repris');
        $this->post("$url/eleves", ['last_name' => 'X', 'class_uid' => 'ailleurs'])->assertSessionHasErrors('class_uid');
        $this->get("$url/eleves?classe=k5&q=junior")->assertOk()->assertSee('Mba Junior')->assertDontSee('Mba Aïcha');

        $this->put("$url/eleves/{$first->uid}", ['class_uid' => 'k5', 'parent_phone' => '066000000', 'famille' => 1] + $aicha)->assertSessionHas('ok');
        $this->assertSame(['k5', '066000000'], array_values($first->refresh()->only(['class_uid', 'parent_phone'])));
        $this->assertSame('066000000', $second->refresh()->parent_phone, 'le nouveau numéro suit la famille');
        $this->put("$url/eleves/{$first->uid}", ['parent_phone' => '066111111'] + $aicha)->assertSessionHas('ok');
        $this->assertSame('066000000', $second->refresh()->parent_phone, 'cet enfant seulement');
        $this->delete("$url/eleves/{$first->uid}")->assertSessionHas('ok');
        $this->assertSame([true, 'Élève retiré', null], array_values($first->refresh()->only(['deleted', 'last_name', 'student_code'])));

        $this->post("$url/personnel", ['name' => 'Mme Ondo', 'role' => 'censeur', 'phone' => '062000000'])->assertSessionHas('ok');
        $censeur = Staff::query()->where('name', 'Mme Ondo')->firstOrFail();
        $this->assertSame('censeur', $censeur->role);
        $this->assertNotNull($censeur->invite_code);
        $this->put("$url/personnel/t1", ['name' => 'M. Prof Corrigé', 'role' => 'teacher'])->assertSessionHas('ok');
        $this->assertSame('M. Prof Corrigé', Staff::query()->where('uid', 't1')->value('name'));
        $this->delete("$url/personnel/t1")->assertSessionHas('ok');
        $this->assertNull(Course::query()->where('uid', 'cma')->value('staff_uid'), 'la matière reste dans la classe');
        $this->delete("$url/personnel/owner")->assertSessionHas('error');
        foreach (['classes', 'eleves', 'personnel', 'matieres', 'cours'] as $table) {
            $this->get("$url/$table")->assertOk();
        }
    }

    public function test_the_console_edits_and_deletes_accounts(): void
    {
        $this->setUpSchool();
        $this->actingAs(User::factory()->create());
        $boss = Account::query()->findOrFail($this->school->refresh()->owner_id);
        $staff = Staff::query()->where('uid', 't1')->firstOrFail();
        $prof = $staff->account;
        $old = $prof->phone;

        $this->put("/gestion/comptes/{$prof->id}", ['name' => 'Mme Corrigée', 'phone' => $boss->phone])->assertSessionHas('error');
        $this->assertSame($old, $prof->refresh()->phone);
        $staff->update(['name' => $prof->name]);
        $this->put("/gestion/comptes/{$prof->id}", ['name' => 'Mme Corrigée', 'phone' => '060 00 00 99'])->assertSessionHas('ok');
        $this->assertSame(['Mme Corrigée', '060000099'], [$prof->refresh()->name, $prof->phone]);
        $this->assertSame('Mme Corrigée', $staff->refresh()->name);
        $this->assertContains('t1', array_column($this->sync($this->boss)->json('rows.staff'), 'uid'));

        $this->delete("/gestion/comptes/{$boss->id}")->assertSessionHas('error');
        $this->assertModelExists($boss);
        $code = $staff->invite_code;
        $this->delete("/gestion/comptes/{$prof->id}")->assertSessionHas('ok');
        $this->assertModelMissing($prof);
        $this->assertNull($staff->refresh()->account_id);
        $this->assertNotSame($code, $staff->invite_code);
    }

    public function test_the_console_imports_students(): void
    {
        $this->setUpSchool();
        $url = "/gestion/ecoles/{$this->school->id}/eleves";
        $this->get($url)->assertRedirect('/gestion/connexion');
        $this->postJson($url, ['rows' => [['last_name' => 'Intrus']], 'save' => true])->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->get($url)->assertOk()->assertSee('Importer des élèves');

        $before = $this->school->students()->count();
        $class = $this->school->classes()->first();
        $full = ['last_name' => 'Nzamba', 'first_name' => 'Éloïse', 'class' => '2nde Z', 'sex' => 'F', 'birth_date' => '2010-03-12', 'birth_place' => 'Oyem', 'matricule' => 'Z-1', 'parent_phone' => '077 90 90 90', 'parent_name' => 'M. Nzamba'];
        $rows = [
            $full,
            ['last_name' => 'Nzamba', 'first_name' => 'Junior', 'class' => '2ND Z', 'parent_phone' => '+241 77 90 90 90', 'birth_date' => '2010-02-31', 'sex' => 'X'],
            ['last_name' => 'Éloïse', 'first_name' => 'NZAMBA', 'class' => '2 Z'],
            ['last_name' => 'Nzamba', 'first_name' => 'Junior', 'class' => '2nde Z', 'birth_place' => 'Oyem'],
            ['last_name' => 'Sansclasse'], ['last_name' => '12'], 'illisible',
        ];
        $expected = ['added' => 2, 'completed' => 0, 'same' => 2, 'no_class' => 1, 'classes' => ['2nde Z']];
        $this->postJson($url, ['rows' => $rows, 'save' => false])->assertOk()->assertExactJson($expected);
        $this->assertSame($before, $this->school->students()->count()); // vérifier n'enregistre rien

        $first = $this->sync($this->boss);
        $this->postJson($url, ['rows' => $rows, 'save' => true])->assertOk()->assertExactJson($expected);
        $new = Student::query()->where('matricule', 'Z-1')->firstOrFail();
        $this->assertSame(['F', '2010-03-12', 'Oyem', 'M. Nzamba'], [$new->sex, substr((string) $new->birth_date, 0, 10), $new->birth_place, $new->parent_name]);
        $brother = Student::query()->where('first_name', 'Junior')->where('last_name', 'Nzamba')->firstOrFail();
        $this->assertSame([$new->class_uid, $new->parent_key, 'M. Nzamba', null, null], [$brother->class_uid, $brother->parent_key, $brother->parent_name, $brother->birth_date, $brother->sex]);
        $this->assertNotNull($new->parent_code);

        // Les téléphones de l'école reçoivent la classe et les élèves.
        $sync = $this->sync($this->boss, [], $first->json('cursor'), $first->json('scope'))->assertOk();
        $this->assertCount(1, $sync->json('rows.classes'));
        $this->assertCount(2, $sync->json('rows.students'));

        // Rejouée, la liste ne crée pas de doublon et ne remplace rien.
        $this->postJson($url, ['rows' => [['last_name' => 'Autre', 'matricule' => 'z 1', 'birth_place' => 'Bitam'], ['last_name' => 'Nzamba', 'first_name' => 'Junior', 'class' => '2nde Z', 'sex' => 'M', 'matricule' => 'Z-2'], ['last_name' => 'Sansclasse']], 'fallback' => $class->uid, 'save' => true])
            ->assertJson(['added' => 1, 'completed' => 1, 'same' => 1, 'no_class' => 0]);
        $this->assertSame(['Nzamba', 'Oyem'], [$new->refresh()->last_name, $new->birth_place]);
        $this->assertSame(['M', 'Z-2'], [$brother->refresh()->sex, $brother->matricule]);
        $this->assertSame($before + 3, $this->school->students()->count());

        $free = School::query()->create(['name' => 'Lycée libre', 'year' => $this->school->year, 'city' => 'Oyem', 'trial_started_at' => now()]);
        $this->get("/gestion/ecoles/{$free->id}/eleves")->assertNotFound();
    }

    public function test_the_console_gives_a_teacher_his_subjects_classes_and_code(): void
    {
        $prof = $this->setUpSchool();
        $url = "/gestion/ecoles/{$this->school->id}/codes";
        $this->get($url)->assertRedirect('/gestion/connexion');
        $this->post($url, ['name' => 'Intrus', 'subjects' => ['ma'], 'classes' => ['ma' => ['k5']]])->assertRedirect('/gestion/connexion');
        $this->actingAs(User::factory()->create());
        $this->get($url)->assertOk()->assertSee('Générer tous les codes');

        // Sans matière, sans classe, ou avec la classe d'une autre école : rien n'est créé.
        $before = Staff::query()->count();
        $this->post($url, ['name' => 'Mme Ada'])->assertSessionHasErrors('subjects');
        $this->post($url, ['name' => 'Mme Ada', 'subjects' => ['ma', 'fr'], 'classes' => ['ma' => ['k5']]])->assertSessionHasErrors('classes');
        $this->post($url, ['name' => 'Mme Ada', 'subjects' => ['ma'], 'classes' => ['ma' => ['ailleurs']]])->assertSessionHasErrors('classes.ma.0');
        $this->assertSame($before, Staff::query()->count());

        $this->post($url, ['name' => 'Mme Ada', 'phone' => '077 11 22 33', 'subjects' => ['ma', 'fr'], 'classes' => ['ma' => ['k6', 'k5'], 'fr' => ['k5']]])->assertSessionHas('ok');
        $ada = Staff::query()->where('name', 'Mme Ada')->firstOrFail();
        $this->assertSame(['teacher', ['ma', 'fr']], [$ada->role, $ada->subject_uids]);
        $this->assertStringStartsWith('E', $ada->invite_code);
        $this->get($url)->assertSee($ada->invite_code);

        // Les maths de 6e changent de main sans être recréées : les notes et le coefficient restent.
        $maths = Course::query()->where('uid', 'cma')->firstOrFail();
        $this->assertSame([$ada->uid, 3.0], [$maths->staff_uid, $maths->coef]);
        $this->assertSame(1, Course::query()->where('class_uid', 'k6')->where('subject_uid', 'ma')->count());
        $this->assertSame([], $this->sync($prof)->json('rows.classes'));

        $token = $this->register('060000009', 'Mme Ada', ['invite' => $ada->invite_code]);
        $this->assertEqualsCanonicalizing(['k6', 'k5'], array_column($this->sync($token)->json('rows.classes'), 'uid'));

        // Modifier ne touche pas à son accès ; la matière retirée reste dans la classe, sans enseignant.
        $this->post($url, ['uid' => $ada->uid, 'name' => 'Mme Ada', 'subjects' => ['ma'], 'classes' => ['ma' => ['k5']]])->assertSessionHas('ok');
        $this->assertNotNull($ada->refresh()->account_id);
        $this->assertNotNull($ada->invite_code, 'le code reste valable après la connexion');
        $this->assertSame([null, false], [$maths->refresh()->staff_uid, $maths->deleted]);

        $this->post("$url/{$ada->uid}")->assertSessionHas('ok');
        $this->assertNull($ada->refresh()->account_id);
        $this->assertNotNull($ada->invite_code);

        // Le proviseur reçoit aussi un nouveau code, sans perdre son école.
        $old = $this->school->staff()->where('uid', 'owner')->value('invite_code');
        $this->post("$url/owner")->assertSessionHas('ok');
        $this->sync($this->boss)->assertUnauthorized();
        $this->postJson('/api/app/enter', ['code' => $old])->assertStatus(422);
        $this->postJson('/api/app/enter', ['code' => $this->school->staff()->where('uid', 'owner')->value('invite_code')])->assertOk()->assertJsonPath('account.spaces.0.owner', true);
    }

    public function test_the_console_prepares_the_codes_of_the_whole_school_at_once(): void
    {
        $this->setUpSchool();
        $this->actingAs(User::factory()->create());
        Student::query()->whereIn('uid', ['a', 'z'])->update(['parent_key' => '77123456', 'parent_phone' => '077 12 34 56', 'parent_name' => 'Papa Abessole']);
        $url = "/gestion/ecoles/{$this->school->id}/codes";

        $this->get($url)->assertOk()->assertDontSee('Papa Abessole');
        $this->get("$url?classe=k6")->assertOk()->assertSee('Abessole')->assertDontSee('Zue');

        Student::query()->where('uid', 'b')->update(['parent_code' => null, 'student_code' => null]);
        [$parent, $pupil] = [$this->student('a')->parent_code, $this->student('a')->student_code];
        $this->post("$url/generer")->assertSessionHas('ok');
        $this->post("$url/generer")->assertSessionHas('ok');
        $this->assertSame([$parent, $pupil], [$this->student('a')->parent_code, $this->student('a')->student_code], 'un code remis ne change pas');
        $page = $this->get("$url?classe=toutes")->assertOk()->assertSee('Biyoghe')->assertSee('Zue')->assertSee($this->student('b')->student_code)->assertSee($this->student('b')->parent_code)
            ->assertSee(Staff::query()->where('uid', 't1')->value('invite_code'))->assertDontSee('À générer');
        $this->assertSame(2, substr_count($page->getContent(), $parent), 'un seul code pour les deux enfants du même parent');

        $free = School::query()->create(['name' => 'Lycée libre', 'year' => $this->school->year, 'city' => 'Oyem', 'trial_started_at' => now()]);
        $this->get("/gestion/ecoles/{$free->id}/codes")->assertNotFound();
    }

    /** @param  array<string, array{0: int, 1: array<string, mixed>}>  $answers */
    private function brevo(array $answers = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $id = 0;
        Http::fake(function (Request $r) use ($answers, &$id) {
            foreach ($answers as $part => [$status, $body]) {
                if (str_contains($r->url().$r->body(), $part)) {
                    return Http::response($body, $status);
                }
            }

            return Http::response(['messageId' => str_contains($r->url(), 'SMS') ? 1000 + ++$id : '<m'.++$id.'@brevo>'], 201);
        });
    }

    public function test_the_console_sends_the_codes_and_reports_who_did_not_get_them(): void
    {
        $this->setUpSchool();
        $this->actingAs(User::factory()->create());
        Student::query()->whereIn('uid', ['a', 'z'])->update(['parent_key' => '77123456', 'parent_phone' => '077 12 34 56', 'parent_name' => 'Papa Abessole', 'parent_email' => 'papa@example.test']);
        Student::query()->where('uid', 'b')->update(['parent_key' => '66000000', 'parent_phone' => '066 00 00 00']);
        $url = "/gestion/ecoles/{$this->school->id}";
        $family = fn (string $uid) => CodeDeliveryService::familyKey($this->student($uid));
        $state = fn (string $key) => app(CodeDeliveryService::class)->people($this->school)[$key]['state'];
        $keys = ['keys' => [$family('a'), $family('b'), $family('c')]];

        $this->brevo();
        $this->postJson("$url/envoi", $keys)->assertUnprocessable();
        $this->get("$url/codes")->assertOk()->assertSee('pas encore activé')->assertSee('sans téléphone ni e-mail');
        $this->post('/gestion/reglages/envoi', ['key' => 'cle-secrete', 'sender' => 'Cartable241', 'mail_from' => 'admin@example.test'])->assertSessionHas('ok');
        $this->assertStringNotContainsString('cle-secrete', (string) DB::table('parametres')->where('key', 'brevo_key')->value('value'));
        $this->get('/gestion/reglages')->assertOk()->assertDontSee('cle-secrete');

        $this->brevo(['24166000000' => [400, ['code' => 'invalid_parameter', 'message' => 'Invalid telephone number']]]);
        $this->postJson("$url/envoi", $keys)->assertOk()->assertJsonPath('count', 2);
        Http::assertSentCount(3); // SMS et e-mail au premier parent, SMS au second, rien pour l'élève sans contact
        Http::assertSent(fn (Request $r) => $r['recipient'] ?? null === '24177123456' && str_contains($r['content'], $this->student('a')->parent_code) && str_contains($r['content'], $this->student('a')->student_code) && str_contains($r['content'], $this->student('z')->student_code));
        $this->assertSame(['waiting', 'failed', 'missing'], [$state($family('a')), $state($family('b')), $state($family('c'))]);

        $this->brevo();
        $this->postJson("$url/envoi", ['keys' => [$family('a')]])->assertOk()->assertJsonPath('count', 0);
        Http::assertNothingSent();

        $this->brevo(['transactionalSMS/statistics' => [200, ['events' => [['event' => 'delivered', 'messageId' => '1'], ['event' => 'hardBounces', 'messageId' => '1001']]]], 'smtp/statistics' => [200, []]]);
        $this->postJson("$url/envoi/suivi", $keys)->assertOk()->assertJsonPath('count', 1);
        $this->assertSame('waiting', $state($family('a')), 'l\'e-mail peut encore arriver');
        $this->travel(25)->hours();
        $this->assertSame('failed', $state($family('a')), 'sans confirmation, on le signale');
        $this->get("$url/codes")->assertOk()->assertSee('Aucune confirmation')->assertSee('Refusé par Brevo');
        $this->brevo(['smtp/statistics' => [200, ['events' => [['event' => 'delivered', 'messageId' => '<m2@brevo>']]]], 'transactionalSMS/statistics' => [200, []]]);
        $this->postJson("$url/envoi/suivi", $keys)->assertOk();
        $this->assertSame('received', $state($family('a')));

        $this->student('a')->forceFill(['student_code' => 'SNOUVEAU2'])->save();
        $this->assertSame('todo', $state($family('a')), 'un nouveau code repart');
        $this->brevo(['transactionalSMS/send' => [402, ['code' => 'not_enough_credits']]]);
        $this->postJson("$url/envoi", ['keys' => [$family('b')]])->assertUnprocessable()->assertJsonPath('message', 'Il n\'y a plus assez de crédits sur le compte Brevo.');
    }

    public function test_the_console_completes_a_missing_contact(): void
    {
        $this->setUpSchool();
        $this->actingAs(User::factory()->create());
        $this->sync($this->boss, ['students' => [['uid' => 'a', 'class_uid' => 'k6', 'last_name' => 'Abessole', 'parent_name' => 'Papa', 'parent_phone' => '077123456', 'parent_email' => 'PAPA@example.test']]])->assertOk();
        $this->assertSame('papa@example.test', $this->student('a')->parent_email);
        $url = "/gestion/ecoles/{$this->school->id}/envoi/contact";
        $key = CodeDeliveryService::familyKey($this->student('b'));

        $this->post($url, ['key' => $key])->assertSessionHasErrors('phone');
        $this->post($url, ['key' => $key, 'phone' => '1234'])->assertSessionHasErrors('phone');
        $this->post($url, ['key' => $key, 'phone' => '+241 77 12 34 56'])->assertSessionHas('ok');
        $b = $this->student('b');
        $this->assertSame(['77123456', 'Papa', 'papa@example.test'], [$b->parent_key, $b->parent_name, $b->parent_email], 'le même parent');
        $this->assertContains('b', array_column($this->sync($this->boss)->json('rows.students'), 'uid'));
        $this->post($url, ['key' => 'p.t1', 'phone' => '066112233', 'email' => 'prof@example.test'])->assertSessionHas('ok');
        $this->assertSame('prof@example.test', Staff::query()->where('uid', 't1')->value('email'));

        // Un téléphone resté sur l'ancienne version donne un autre parent : l'adresse du premier ne doit pas recevoir ses codes.
        $this->travel(1)->minutes();
        $this->sync($this->boss, ['students' => [['uid' => 'a', 'class_uid' => 'k6', 'last_name' => 'Abessole', 'parent_name' => 'Autre', 'parent_phone' => '066999999']]])->assertOk();
        $this->assertNull($this->student('a')->parent_email);
        $this->assertSame(['24177123456', '33612345678', null, null], array_map(CodeDeliveryService::international(...), ['00241 077 12 34 56', '+33 6 12 34 56 78', '01 23 45', null]));
    }

    public function test_the_subjects_of_a_teacher_survive_an_old_application(): void
    {
        $this->sync($this->boss, ['staff' => [['uid' => 't5', 'name' => 'M. Koumba', 'subject_uids' => ['ma', 'ma', ['x'], 'fr']]]])->assertJsonPath('rejected', []);
        $teacher = Staff::query()->where('uid', 't5')->firstOrFail();
        $this->assertSame(['ma', 'fr'], $teacher->subject_uids);

        $this->travel(1)->minutes();
        $rows = $this->sync($this->boss, ['staff' => [['uid' => 't5', 'name' => 'M. Koumba Paul']]])->json('rows.staff');
        $this->assertSame(['M. Koumba Paul', ['ma', 'fr']], [$teacher->refresh()->name, $teacher->subject_uids]);
        $this->assertSame(['ma', 'fr'], collect($rows)->firstWhere('uid', 't5')['subject_uids']);
    }

    public function test_the_demo_school_builds(): void
    {
        $this->artisan('cartable:demo')->assertSuccessful();
        $this->artisan('cartable:demo')->assertSuccessful(); // rejouable
        $token = $this->postJson('/api/app/login', ['phone' => '060000004', 'code' => '241241'])->json('token');
        $this->api($token, 'GET', '/family')->assertJsonPath('children.0.relation', 'student')->assertJsonCount(1, 'children.0.reports');
    }

    public function test_removing_a_student_erases_personal_data(): void
    {
        $this->setUpSchool();
        $student = Student::query()->where('school_id', $this->school->id)->where('class_uid', 'k6')->firstOrFail();
        [$uid, $name] = [$student->uid, $student->last_name];
        $this->sync($this->boss, ['absences' => [['uid' => "2026-10-05.M.$uid", 'student_uid' => $uid, 'class_uid' => 'k6', 'day' => '2026-10-05', 'slot' => 'M', 'kind' => 'absence', 'reason' => 'Malade']]])->assertOk();
        $this->assertDatabaseHas('absences', ['student_uid' => $uid, 'reason' => 'Malade']);
        $since = $this->school->fresh()->rev;

        $res = $this->sync($this->boss, ['students' => [['uid' => $uid, 'deleted' => true, 'last_name' => $name, 'class_uid' => 'k6']]], $since, 'direction')->assertOk();

        $this->assertSame([], $res->json('rejected'));
        $this->assertDatabaseMissing('eleves', ['uid' => $uid, 'last_name' => $name]);
        $this->assertNull($student->fresh()->parent_code);
        $this->assertDatabaseHas('absences', ['student_uid' => $uid, 'reason' => null, 'deleted' => true]);
        $this->assertStringContainsString("2026-10-05.M.$uid", $res->getContent()); // le téléphone est prévenu
    }

    public function test_the_gabon_directory_loads_once_and_a_school_can_take_its_entry(): void
    {
        $this->seed();
        $count = School::query()->count();
        $this->assertGreaterThan(250, $count);
        $this->seed(); // rejouable
        $this->assertSame($count, School::query()->count());

        $this->actingAs(User::factory()->create());
        $this->get('/gestion')->assertOk()->assertViewHas('total', 1)->assertViewHas('directory', $count - 1);
        $this->get('/gestion/ecoles?statut=repertoire')->assertOk()->assertSee('Pas encore ouverte');
        $entry = School::query()->where('name', 'Lycée National Léon Mba')->firstOrFail();
        $this->get("/gestion/ecoles/{$entry->id}")->assertOk()->assertSee('Estuaire');

        $this->travel(200)->days(); // l'essai part de l'inscription, pas du chargement
        $this->register('060000077', 'Proviseur', ['school' => ['name' => 'lycee national leon mba', 'city' => 'Libreville']]);
        $this->assertSame($count, School::query()->count());
        $this->assertSame('essai', $entry->refresh()->status());
        $this->assertSame(1, $entry->staff()->count());

        // Une école déjà ouverte ne se reprend pas et ne se crée pas en double.
        $head = ['head' => 'Autre', 'phone' => '060000078'];
        $this->post('/gestion/ecoles', $head + ['name' => 'Lycée National Léon Mba', 'city_id' => $entry->city_id])->assertSessionHas('error');
        $this->post("/gestion/ecoles/{$entry->id}/proviseur", $head)->assertSessionHas('error');
        $this->assertSame('Proviseur', $entry->refresh()->head);
        $this->assertSame($count, School::query()->count());
    }

    public function test_a_school_is_picked_from_the_list(): void
    {
        $this->seed();
        $city = City::query()->where('name', 'Port-Gentil')->firstOrFail();
        $list = fn () => collect($this->getJson('/api/app/places/schools')->assertOk()->json('schools'))->where('cityId', $city->id);
        $this->assertGreaterThan(10, $list()->count());
        $pick = $list()->first();
        $this->assertFalse($pick['taken']);
        $count = School::query()->count();

        foreach (range(1, 20) as $i) {
            $list(); // parcourir les villes ne doit pas bloquer l'inscription qui suit
        }
        $token = $this->register('060000077', 'Proviseur', ['school' => ['id' => $pick['id']]]);
        $this->assertSame($count, School::query()->count());
        $this->assertSame($pick['name'], $this->api($token, 'GET', '/me')->json('account.spaces.0.school.name'));
        $this->assertTrue($list()->firstWhere('id', $pick['id'])['taken']);

    }

    public function test_the_code_alone_opens_what_it_belongs_to(): void
    {
        $prof = $this->setUpSchool();
        $code = Staff::query()->where('uid', 't1')->value('invite_code');
        $this->postJson('/api/app/invite', ['invite' => $code])->assertOk()->assertJson(['type' => 'staff', 'name' => 'M. Prof', 'teaches' => [['subject' => 'Maths', 'classes' => ['6e']]]]);
        $this->postJson('/api/app/enter', ['code' => 'E22222222'])->assertStatus(422);
        $this->postJson('/api/app/enter', ['code' => $this->school->classes()->where('uid', 'k6')->value('grades_code')])->assertStatus(422);

        // L'enseignant retrouve son compte sur un second téléphone, mais ce code n'ouvre pas ses autres espaces.
        $this->api($prof, 'POST', '/join', ['invite' => $this->student('z')->parent_code])->assertOk();
        $entered = $this->postJson('/api/app/enter', ['code' => strtolower($code)])->assertOk()->assertJsonCount(1, 'account.spaces')->assertJsonPath('account.spaces.0.role', 'teacher');
        $second = $entered->json('token');
        $this->assertSame(['k6'], array_column($this->sync($second)->assertOk()->json('rows.classes'), 'uid'));
        $this->api($second, 'GET', '/family')->assertJsonCount(0, 'children');
        $this->api($prof, 'GET', '/family')->assertJsonCount(1, 'children');
        $this->api($second, 'POST', '/join', ['invite' => $this->student('z')->parent_code])->assertOk();
        $this->api($second, 'GET', '/family')->assertJsonCount(1, 'children');

        // L'élève et ses deux parents : chaque téléphone a son propre compte.
        [$parent, $pupil] = [$this->student('a')->parent_code, $this->student('a')->student_code];
        [$mum, $dad] = array_map(fn () => $this->postJson('/api/app/enter', ['code' => $parent])->assertOk()->assertJsonPath('account.phone', null)->json('token'), [1, 2]);
        $child = $this->postJson('/api/app/enter', ['code' => $pupil])->assertOk()->assertJsonPath('account.spaces.0.role', 'student')->json('token');
        $this->api($mum, 'POST', '/join', ['invite' => $this->student('b')->parent_code])->assertOk();
        $this->api($mum, 'GET', '/family')->assertJsonCount(2, 'children');
        $this->api($dad, 'GET', '/family')->assertJsonCount(1, 'children');
        $this->api($child, 'GET', '/family')->assertJsonCount(1, 'children')->assertJsonPath('children.0.relation', 'student');
        $this->sync($child)->assertForbidden();

        // Se déconnecter ne laisse pas de compte vide ; supprimer demande le code.
        $before = Account::query()->count();
        $this->api($dad, 'POST', '/logout')->assertOk();
        $this->assertSame([$before - 1, 1], [Account::query()->count(), $this->student('a')->parents]);
        $this->api($mum, 'POST', '/account/delete', ['code' => $this->student('z')->parent_code])->assertStatus(422);
        $this->api($mum, 'POST', '/account/delete', ['code' => $parent])->assertOk();
        $this->assertSame(0, $this->student('a')->parents);
    }

    public function test_the_phones_of_a_family_do_not_pile_up(): void
    {
        $this->setUpSchool();
        $code = $this->student('a')->parent_code;
        $first = $this->postJson('/api/app/enter', ['code' => $code])->assertOk()->json('token');
        for ($i = 0; $i < AccountService::MAX_PARENTS; $i++) {
            $last = $this->postJson('/api/app/enter', ['code' => $code])->assertOk()->json('token');
        }
        $this->assertSame(AccountService::MAX_PARENTS, $this->student('a')->parents);
        $this->api($first, 'GET', '/family')->assertUnauthorized();
        $this->api($last, 'GET', '/family')->assertJsonCount(1, 'children');
    }

    public function test_classes_and_grades_keep_their_history(): void
    {
        $prof = $this->setUpSchool();
        $year = $this->school->year;
        $this->assertSame([[$year, '6e']], array_map(fn ($r) => [$r['year'], $r['class']], $this->student('a')->class_history));

        // Un vrai changement ajoute une classe ; une erreur corrigée le jour même la remplace.
        $row = fn (string $class) => ['students' => [['uid' => 'a', 'class_uid' => $class, 'last_name' => 'Abessole']]];
        $this->travel(5)->days();
        $this->sync($this->boss, $row('k5'))->assertJsonPath('rejected', []);
        $this->assertSame(['6e', '5e'], array_column($this->student('a')->class_history, 'class'));
        $this->travel(1)->minutes();
        $this->sync($this->boss, $row('k6'))->assertJsonPath('rejected', []);
        $this->assertSame(['6e'], array_column($this->student('a')->class_history, 'class'));

        $this->sync($prof, $this->eval('h1', 'cma', ['a' => 8]))->assertJsonPath('rejected', []);
        $this->travel(5)->minutes();
        $this->sync($prof, $this->eval('h1', 'cma', ['a' => 12]))->assertJsonPath('rejected', []);
        $this->travel(5)->minutes();
        $this->sync($prof, $this->eval('h1', 'cma', ['a' => 12]))->assertJsonPath('rejected', []);
        $grade = collect($this->sync($prof)->json('rows.grades'))->firstWhere('uid', 'h1.a');
        $this->assertSame([[8, 'M. Prof']], array_map(fn ($h) => [(int) $h['value'], $h['by']], $grade['history']));
    }

    public function test_the_console_creates_the_head_who_only_enters_a_code(): void
    {
        $this->seed();
        $city = City::query()->where('name', 'Port-Gentil')->firstOrFail();
        $entry = School::query()->where('city_id', $city->id)->firstOrFail();
        $this->post("/gestion/ecoles/{$entry->id}/proviseur", ['head' => 'X', 'phone' => '060000077'])->assertRedirect('/gestion/connexion');
        $this->actingAs(User::factory()->create());

        $this->post("/gestion/ecoles/{$entry->id}/proviseur", ['head' => 'M. Obiang'])->assertSessionHasErrors('phone');
        $this->post("/gestion/ecoles/{$entry->id}/proviseur", ['head' => 'M. Obiang', 'phone' => '12'])->assertSessionHas('error');
        $this->assertTrue($entry->refresh()->inDirectory());
        $this->post("/gestion/ecoles/{$entry->id}/proviseur", ['head' => 'M. Obiang', 'phone' => '060000070'])->assertSessionHas('ok');
        $code = $entry->staff()->value('invite_code');
        $this->get("/gestion/ecoles/{$entry->id}")->assertOk()->assertSee($code);
        $this->get("/gestion/ecoles/{$entry->id}/codes")->assertOk();

        // Numéro corrigé avant sa connexion : même code.
        $this->post("/gestion/ecoles/{$entry->id}/proviseur", ['head' => 'M. Obiang', 'phone' => '+241 60 00 00 77'])->assertSessionHas('ok');
        $this->assertSame([$code], $entry->staff()->pluck('invite_code')->all());

        $this->travel(200)->days(); // l'essai part de sa première connexion
        $this->postJson('/api/app/invite', ['invite' => $code])->assertOk()->assertJson(['type' => 'staff', 'role' => 'direction', 'name' => 'M. Obiang', 'phone' => '060000077', 'school' => $entry->name]);
        $token = $this->register('060000077', 'M. Obiang', ['invite' => $code]);
        $this->api($token, 'GET', '/me')->assertJsonPath('account.spaces.0.role', 'direction')->assertJsonPath('account.spaces.0.owner', true)->assertJsonPath('account.spaces.0.school.status', 'essai');
        $this->post("/gestion/ecoles/{$entry->id}/proviseur", ['head' => 'Autre', 'phone' => '060000079'])->assertSessionHas('error');

        // Absente de la liste : elle est créée avec son proviseur.
        $count = School::query()->count();
        $this->get('/gestion/ecoles/nouvelle')->assertOk();
        $this->post('/gestion/ecoles', ['name' => 'École Toute Neuve', 'city_id' => $city->id, 'head' => 'Mme Neuve', 'phone' => '060000078'])->assertSessionHas('ok');
        $this->assertSame($count + 1, School::query()->count());
        $this->assertTrue(collect($this->getJson('/api/app/places/schools')->json('schools'))->firstWhere('name', 'École Toute Neuve')['taken']);
        $this->api($token, 'POST', '/schools', ['name' => 'Autre École'])->assertNotFound();
    }

    public function test_provinces_and_cities_feed_the_school_form(): void
    {
        $this->assertNull($this->school->city_id); // inscrite avant le référentiel, ville tapée
        $this->seed();
        $this->assertSame('Woleu-Ntem', $this->school->refresh()->place->province->name);
        $this->assertSame(0, School::query()->whereNull('city_id')->count());

        $places = $this->getJson('/api/app/places')->assertOk()->assertJsonCount(9, 'provinces')->json('provinces');
        $this->assertSame('Estuaire', $places[0]['name']);
        $city = collect($places)->firstWhere('name', 'Nyanga')['cities'][0];

        $token = $this->register('060000080', 'Chef', ['school' => ['name' => 'Well École', 'city_id' => $city['id']]]);
        $this->api($token, 'GET', '/me')->assertJsonPath('account.spaces.0.school.city', $city['name'])->assertJsonPath('account.spaces.0.school.province', 'Nyanga');

        // Réglages de l'école : liste, puis ancienne application qui n'envoie que le nom.
        $settings = ['name' => 'École Test', 'year' => '2026-2027', 'terms' => 3];
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}", $settings + ['city_id' => $city['id']])->assertOk();
        $this->assertSame($city['name'], $this->school->refresh()->city);
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}", $settings + ['city' => 'port gentil'])->assertOk();
        $this->assertSame('Port-Gentil', $this->school->refresh()->city);
    }

    public function test_the_console_manages_provinces_and_cities(): void
    {
        $this->get('/gestion/referentiels')->assertRedirect('/gestion/connexion');
        $this->actingAs(User::factory()->create());
        $this->get('/gestion/referentiels')->assertOk(); // encore vide
        $this->seed();
        $oyem = City::query()->where('name', 'Oyem')->firstOrFail();
        $this->get('/gestion/referentiels?province='.$oyem->province_id)->assertOk()->assertSee('Minvoul');

        $this->post("/gestion/provinces/{$oyem->province_id}/villes", ['name' => ' oyem '])->assertSessionHasErrors('name');
        $this->post("/gestion/provinces/{$oyem->province_id}/villes", ['name' => 'Bolossoville'])->assertSessionHas('ok');
        $new = City::query()->where('name', 'Bolossoville')->firstOrFail();
        $this->post("/gestion/ecoles/{$this->school->id}/ville", ['city_id' => $new->id])->assertSessionHas('ok');
        $this->get("/gestion/ecoles?province={$new->province_id}&ville={$new->id}")->assertOk()->assertSee('École Test')->assertDontSee('Lycée Richard');
        $this->get("/gestion/ecoles/{$this->school->id}")->assertOk()->assertSee('Bolossoville, Woleu-Ntem');

        $this->put("/gestion/villes/{$new->id}", ['name' => 'Bolossoville 2', 'province_id' => $new->province_id])->assertSessionHas('ok');
        $this->assertSame('Bolossoville 2', $this->school->refresh()->city);
        $this->delete("/gestion/villes/{$new->id}")->assertSessionHas('error');
        $this->delete("/gestion/provinces/{$new->province_id}")->assertSessionHas('error');

        $this->post('/gestion/provinces', ['name' => 'Essai'])->assertSessionHas('ok');
        $province = Province::query()->where('name', 'Essai')->firstOrFail();
        $this->put("/gestion/provinces/{$province->id}", ['name' => 'Essai 2'])->assertSessionHas('ok');
        $this->delete("/gestion/provinces/{$province->id}")->assertSessionHas('ok');
        $this->assertSame(9, Province::query()->count());
    }

    private function payment(string $uid, string $student, int $amount, array $more = []): array
    {
        return $more + ['uid' => $uid, 'student_uid' => $student, 'amount' => $amount, 'paid_on' => '2026-10-05', 'method' => 'especes', 'number' => 'R-'.$uid];
    }

    public function test_payments_can_only_be_cancelled(): void
    {
        $this->setUpSchool();
        $this->sync($this->boss, ['payments' => [$this->payment('p1', 'a', 50000, ['author_name' => 'Pirate'])]])->assertJsonPath('rejected', [])->assertJsonPath('rows.payments.0.author_name', 'Directrice');

        $this->travel(1)->minutes();
        $this->sync($this->boss, ['payments' => [$this->payment('p1', 'b', 10)]])->assertJsonPath('rows.payments.0.amount', 50000)->assertJsonPath('rows.payments.0.student_uid', 'a');
        $this->sync($this->boss, ['payments' => [$this->payment('p1', 'a', 50000, ['deleted' => true])]])->assertJsonCount(1, 'rejected');

        $this->travel(1)->minutes();
        $this->sync($this->boss, ['payments' => [$this->payment('p1', 'a', 50000, ['cancelled' => true, 'cancel_reason' => 'Erreur'])]])->assertJsonPath('rows.payments.0.cancelled', true)->assertJsonPath('rows.payments.0.cancelled_by', 'Directrice');
        $this->travel(1)->minutes();
        $this->sync($this->boss, ['payments' => [$this->payment('p1', 'a', 50000)]])->assertJsonPath('rows.payments.0.cancelled', true)->assertJsonPath('rows.payments.0.cancel_reason', 'Erreur');

        $bad = [$this->payment('p2', 'inconnu', 100), $this->payment('p3', 'a', 0), $this->payment('p4', 'a', -5), ['method' => 'troc'] + $this->payment('p5', 'a', 100)];
        $this->sync($this->boss, ['payments' => $bad])->assertJsonCount(4, 'rejected');
        $this->assertDatabaseCount('paiements', 1);
    }

    public function test_money_is_hidden_from_teachers_students_and_other_families(): void
    {
        $prof = $this->setUpSchool();
        $year = $this->school->year;
        $this->sync($this->boss, [
            'fees' => [['uid' => 'f1', 'name' => 'Inscription', 'amount' => 20000], ['uid' => 'f2', 'name' => 'Tranche 6e', 'class_uid' => 'k6', 'amount' => 90000], ['uid' => 'f3', 'name' => 'Tranche 5e', 'class_uid' => 'k5', 'amount' => 80000], ['uid' => 'f4', 'name' => 'Ancienne', 'amount' => 1, 'year' => '2020-2021']],
            'payments' => [$this->payment('pa', 'a', 30000), $this->payment('pb', 'b', 77777), $this->payment('pc', 'a', 5000, ['cancelled' => true])],
        ])->assertJsonPath('rejected', [])->assertJsonPath('rows.fees.0.year', $year);

        $seen = $this->sync($prof, ['fees' => [['uid' => 'f1', 'name' => 'x', 'amount' => 1]], 'payments' => [$this->payment('px', 'a', 1)]])->assertJsonCount(2, 'rejected');
        $this->assertSame([[], []], [$seen->json('rows.fees'), $seen->json('rows.payments')]);

        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $child = $this->register('060000004', 'Élève', ['invite' => $this->student('a')->student_code]);
        $fees = $this->api($parent, 'GET', '/family')->json('children.0.fees');
        $this->assertEqualsCanonicalizing(['Inscription', 'Tranche 6e'], array_column($fees['lines'], 'name'));
        $this->assertSame([30000], array_column($fees['payments'], 'amount'));
        $this->assertNull($this->api($child, 'GET', '/family')->json('children.0.fees'));
    }

    public function test_payments_stay_in_the_books_when_a_student_leaves(): void
    {
        $this->setUpSchool();
        $this->sync($this->boss, ['payments' => [$this->payment('p1', 'a', 50000, ['reference' => 'AM-123'])]]);
        $this->sync($this->boss, ['students' => [['uid' => 'a', 'deleted' => true, 'last_name' => 'Abessole']]])->assertJsonPath('rejected', []);
        $this->assertDatabaseHas('paiements', ['uid' => 'p1', 'amount' => 50000, 'reference' => null, 'deleted' => false]);
    }

    private function absence(string $day, string $student, string $kind = 'absence', bool $justified = false): array
    {
        return ['uid' => "$day.M.$student", 'student_uid' => $student, 'class_uid' => 'k6', 'day' => $day, 'slot' => 'M', 'kind' => $kind, 'justified' => $justified];
    }

    public function test_reports_count_the_absences_of_their_term_and_the_year_so_far(): void
    {
        $this->setUpSchool();
        $y = (int) substr($this->school->year, 0, 4);
        $n = $y + 1;
        $this->sync($this->boss, ['absences' => [
            $this->absence("$y-06-10", 'a'), // année précédente
            $this->absence("$y-10-05", 'a'), $this->absence("$y-10-06", 'a', 'absence', true), $this->absence("$y-10-07", 'a', 'retard'),
            $this->absence("$n-01-01", 'a'), $this->absence("$n-04-01", 'a', 'retard'),
        ]])->assertJsonPath('rejected', []);
        $of = fn (int $term) => $this->api($this->boss, 'POST', "/schools/{$this->school->id}/reports", ['class' => 'k6', 'term' => $term, 'action' => 'preview'])->json('reports.0.absences');

        $this->assertSame(['total' => 2, 'unjustified' => 1, 'late' => 1, 'year' => ['total' => 2, 'unjustified' => 1, 'late' => 1]], $of(1));
        $this->assertSame(['total' => 1, 'unjustified' => 1, 'late' => 0, 'year' => ['total' => 3, 'unjustified' => 2, 'late' => 1]], $of(2));
        $this->assertSame(['total' => 0, 'unjustified' => 0, 'late' => 1, 'year' => ['total' => 3, 'unjustified' => 2, 'late' => 2]], $of(3));

        $settings = ['name' => 'École Test', 'year' => $this->school->year, 'terms' => 3];
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}", $settings + ['term_starts' => ["$n-03-01", "$n-02-01"]])->assertStatus(422);
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}", $settings + ['term_starts' => ["$y-10-06", "$n-03-15"]])->assertOk()->assertJsonPath('account.spaces.0.school.termStarts.0', "$y-10-06");
        $this->assertSame(1, $of(1)['total'], 'le 6 octobre passe au 2e trimestre');
    }

    public function test_the_timetable_reaches_teachers_and_families(): void
    {
        $prof = $this->setUpSchool();
        $lesson = fn (string $uid, string $course, string $from, string $to) => ['uid' => $uid, 'course_uid' => $course, 'weekday' => 1, 'starts_at' => $from, 'ends_at' => $to, 'room' => 'S1'];
        $this->sync($this->boss, ['lessons' => [$lesson('h1', 'cma', '08:00', '09:00'), $lesson('h2', 'cfr', '09:00', '10:00'), $lesson('h3', 'cfr', '10:00', '09:00')]])->assertJsonPath('rejected.0.uid', 'h3');
        $this->assertSame(['h1'], array_column($this->sync($prof)->json('rows.lessons'), 'uid'));
        $this->sync($prof, ['lessons' => [$lesson('h1', 'cma', '11:00', '12:00')]])->assertJsonPath('rejected.0.uid', 'h1');
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $this->assertSame(['h1', 'h2'], array_column($this->api($parent, 'GET', '/family')->json('children.0.lessons'), 'uid'));
    }

    public function test_the_next_year_moves_students_and_keeps_the_past(): void
    {
        $prof = $this->setUpSchool();
        $year = $this->school->year;
        $n = (int) substr($year, 5);
        $this->sync($this->boss, $this->eval('v1', 'cma', ['a' => 12, 'b' => 8]) + [
            'remarks' => [['uid' => '1._.a', 'student_uid' => 'a', 'term' => 1, 'text' => 'Bien']],
            'fees' => [['uid' => 'f1', 'name' => 'Inscription', 'amount' => 50000, 'due_on' => "$n-01-10"]],
            'payments' => [$this->payment('p1', 'a', 20000), $this->payment('p2', 'b', 60000), $this->payment('p3', 'c', 50000)],
        ])->assertJsonPath('rejected', []);
        $reports = "/schools/{$this->school->id}/reports";
        $this->api($this->boss, 'POST', $reports, ['class' => 'k6', 'term' => 1, 'action' => 'publish'])->assertOk();
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);

        $path = "/schools/{$this->school->id}/year";
        $moves = ['a' => 'k5', 'b' => 'k6', 'c' => 'out'];
        $this->api($prof, 'POST', $path, ['from' => $year, 'moves' => $moves])->assertStatus(403);
        $this->api($this->boss, 'POST', $path, ['from' => $year, 'moves' => $moves])->assertStatus(422); // z n'a pas de décision
        $this->assertSame($year, $this->school->fresh()->year);
        $this->api($this->boss, 'POST', $path, ['from' => $year, 'moves' => $moves + ['z' => 'out'], 'copy_fees' => true])->assertOk()->assertJsonPath('account.spaces.0.school.year', $n.'-'.($n + 1));
        $this->api($this->boss, 'POST', $path, ['from' => $year, 'moves' => $moves + ['z' => 'out']])->assertStatus(422); // pas deux fois

        $this->assertSame(['k5', 'k6', null], [$this->student('a')->class_uid, $this->student('b')->class_uid, $this->student('c')->class_uid]);
        $child = $this->api($parent, 'GET', '/family')->json('children.0');
        $this->assertSame([$year], array_column($child['reports'], 'year'), 'l\'ancien bulletin reste lisible');
        $this->assertSame([[$year, '6e'], [$n.'-'.($n + 1), '5e']], array_map(fn ($r) => [$r['year'], $r['class']], $child['history']));
        $this->assertSame([$year, $n.'-'.($n + 1)], array_column($this->student('b')->class_history, 'year'), 'un redoublant a deux années');
        $this->assertSame([], $child['evaluations']);
        $this->assertEqualsCanonicalizing([30000, 50000], array_column($child['fees']['lines'], 'amount'), 'le reste dû suit l\'élève');
        $rows = $this->sync($this->boss)->json('rows');
        $this->assertSame([10000], array_values(array_column(array_filter($rows['payments'], fn ($p) => $p['method'] === 'remise'), 'amount')), 'le trop-perçu est rendu en avance');
        $this->assertSame([], $rows['remarks']);

        // Un paiement envoyé en retard compte sur la dette reportée ; ceux de l'année close ne s'annulent plus.
        $this->sync($this->boss, ['payments' => [$this->payment('p9', 'a', 5000, ['year' => $year])]])->assertJsonPath('rejected', []);
        $this->assertSame([5000], array_column($this->api($parent, 'GET', '/family')->json('children.0.fees.payments'), 'amount'));
        $this->sync($this->boss, ['payments' => [$this->payment('p1', 'a', 20000, ['year' => $year, 'cancelled' => true])]])->assertJsonPath('rejected.0.uid', 'p1');

        // La nouvelle année a son propre 1er trimestre : le redoublant repart à zéro, l'ancien bulletin ne bouge pas.
        $this->assertNull($this->api($this->boss, 'POST', $reports, ['class' => 'k6', 'term' => 1, 'action' => 'preview'])->json('reports.0.avg'));
        $this->sync($this->boss, $this->eval('v9', 'cma', ['b' => 15]));
        $this->api($this->boss, 'POST', $reports, ['class' => 'k6', 'term' => 1, 'action' => 'publish'])->assertJsonPath('published', 1);
        $mine = array_values(array_filter($this->sync($this->boss)->json('rows.reports'), fn ($r) => $r['student_uid'] === 'b'));
        $this->assertEqualsCanonicalizing([8, 15], array_map(fn ($r) => $r['data']['avg'], $mine));
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}", ['name' => 'École Test', 'year' => $year, 'terms' => 3])->assertStatus(422);
    }

    public function test_parents_are_alerted_of_each_absence(): void
    {
        $prof = $this->setUpSchool();
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $pupil = $this->register('060000004', 'Élève', ['invite' => $this->student('a')->student_code]);
        $other = $this->register('060000005', 'Autre', ['invite' => $this->student('b')->parent_code]);
        $clock = now()->getTimestampMs();
        $mark = function (string $kind, bool $deleted = false, ?string $day = null) use ($prof, &$clock) {
            $day ??= now()->format('Y-m-d');
            $this->sync($prof, ['absences' => [['uid' => "$day.M.a", 'student_uid' => 'a', 'class_uid' => 'k6', 'day' => $day, 'slot' => 'M', 'kind' => $kind, 'deleted' => $deleted, 'updatedAt' => ++$clock]]])->assertJsonPath('rejected', []);
        };
        $read = fn (string $who, int $after) => $this->api($who, 'GET', "/alerts?after=$after")->assertOk();

        $this->api($parent, 'GET', '/alerts')->assertOk()->assertExactJson(['alerts' => [], 'last' => 0]);

        // Erreur corrigée avant que le parent la reçoive : aucune alerte.
        $mark('absence');
        $mark('absence', true);
        $this->assertSame([], $read($parent, 0)->json('alerts'));

        $mark('absence');
        $res = $read($parent, 0)->assertJsonCount(1, 'alerts')->assertJsonPath('alerts.0.title', 'Absence signalée');
        $this->assertStringContainsString('Abessole (6e)', $res->json('alerts.0.body'));
        $this->assertStringContainsString('matin', $res->json('alerts.0.body'));
        $read($pupil, 0)->assertJsonCount(1, 'alerts'); // l'élève sait aussi ce qui le concerne
        $this->assertSame([], $read($other, 0)->json('alerts'));

        // Même absence renvoyée : pas de doublon. Changée ou retirée ensuite : correction.
        $last = $res->json('last');
        $mark('absence');
        $this->assertSame([], $read($parent, $last)->json('alerts'));
        $mark('retard');
        $last = $read($parent, $last)->assertJsonPath('alerts.0.title', 'Correction : retard signalé')->json('last');
        $mark('retard', true);
        $last = $read($parent, $last)->assertJsonPath('alerts.0.title', 'Correction : élève présent')->json('last');
        $mark('absence');
        $last = $read($parent, $last)->assertJsonPath('alerts.0.title', 'Absence signalée')->json('last');
        $mark('absence', true);
        $mark('absence');
        $this->assertSame([], $read($parent, $last)->json('alerts'), 'le parent sait déjà');

        // Un vieil appel n'alarme plus ; un nouveau téléphone n'annonce pas le passé.
        $mark('absence', false, now()->subDays(20)->format('Y-m-d'));
        $this->assertSame([], $read($parent, $last)->json('alerts'));
        $this->api($parent, 'GET', '/alerts')->assertExactJson(['alerts' => [], 'last' => $last]);

        $this->flushHeaders()->getJson('/api/app/alerts')->assertUnauthorized();
    }

    public function test_each_person_is_notified_of_what_concerns_them(): void
    {
        $this->travelTo(now()->setTime(9, 0));
        $prof = $this->setUpSchool();
        $this->sync($this->boss, ['staff' => [['uid' => 't2', 'name' => 'Mme Autre'], ['uid' => 'ce', 'name' => 'M. Censeur', 'role' => 'censeur']], 'courses' => [['uid' => 'c5', 'class_uid' => 'k5', 'subject_uid' => 'ma', 'staff_uid' => 't2', 'coef' => 1]]]);
        $colleague = $this->register('060000012', 'Mme Autre', ['invite' => Staff::query()->where('uid', 't2')->value('invite_code')]);
        $censeur = $this->register('060000013', 'M. Censeur', ['invite' => Staff::query()->where('uid', 'ce')->value('invite_code')]);
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $pupil = $this->register('060000004', 'Élève', ['invite' => $this->student('a')->student_code]);
        $other = $this->register('060000005', 'Autre', ['invite' => $this->student('z')->parent_code]);
        $titles = fn (string $who) => array_column($this->api($who, 'GET', '/notifications')->assertOk()->json('notifications'), 'title');
        $day = now()->format('Y-m-d');
        $later = fn (int $s) => now()->getTimestampMs() + $s;

        // Notes : la famille de l'élève et la direction, pas l'auteur ni les autres familles.
        $this->sync($prof, $this->eval('v1', 'cma', ['a' => 14.5, 'b' => 8]))->assertJsonPath('rejected', []);
        $this->assertSame(['Nouvelle note : Maths'], $titles($parent));
        $this->assertSame(['Nouvelle note : Maths'], $titles($pupil));
        $this->assertStringContainsString('Abessole (6e) : Devoir, 14,5/20', $this->api($parent, 'GET', '/notifications')->json('notifications.0.body'));
        $this->assertSame(['Notes en 6e : Maths'], $titles($this->boss));
        $this->assertStringContainsString('2 élèves', $this->api($this->boss, 'GET', '/notifications')->json('notifications.0.body'));
        $this->assertSame([[], [], [], []], array_map($titles, [$prof, $colleague, $censeur, $other]));

        // Renvoyée sans changement : rien. Corrigée : un seul avis, à jour.
        $grade = ['uid' => 'v1.a', 'eval_uid' => 'v1', 'student_uid' => 'a', 'absent' => false];
        $id = $this->api($parent, 'GET', '/notifications')->json('notifications.0.id');
        $this->sync($prof, ['grades' => [$grade + ['value' => 14.5, 'updatedAt' => $later(1)]]]);
        $this->assertSame($id, $this->api($parent, 'GET', '/notifications')->json('notifications.0.id'));
        $this->sync($prof, ['grades' => [$grade + ['value' => 15, 'updatedAt' => $later(2)]]]);
        $this->assertSame(['Note modifiée : Maths'], $titles($parent));

        // Appel : un résumé pour la direction.
        $row = fn (string $s, string $kind) => ['uid' => "$day.M.$s", 'student_uid' => $s, 'class_uid' => 'k6', 'day' => $day, 'slot' => 'M', 'kind' => $kind];
        $this->sync($prof, ['absences' => [$row('a', 'absence'), $row('b', 'absence'), $row('c', 'retard')]])->assertJsonPath('rejected', []);
        $roll = $this->api($this->boss, 'GET', '/notifications')->assertJsonPath('notifications.0.title', 'Appel en 6e')->assertJsonPath('notifications.0.space', 's'.$this->school->id)->assertJsonPath('notifications.0.class', 'k6');
        $this->assertStringContainsString('M. Prof : 2 absents, 1 retard.', $roll->json('notifications.0.body'));
        $this->assertSame('Absence signalée', $titles($parent)[0]);

        // Motif du parent : la direction, sans le texte.
        $child = $this->api($parent, 'GET', '/family')->json('children.0');
        $this->api($parent, 'POST', "/family/{$child['id']}/absences/{$child['absences'][0]['id']}", ['reason' => 'paludisme'])->assertOk();
        $this->assertStringNotContainsString('paludisme', $this->api($this->boss, 'GET', '/notifications')->assertJsonPath('notifications.0.kind', 'motif')->content());

        // Devoir d'une classe, puis message au personnel ; supprimé, il disparaît.
        $this->sync($prof, ['notices' => [['uid' => 'n1', 'kind' => 'devoir', 'audience' => 'class', 'class_uid' => 'k6', 'title' => 'Page 12']]]);
        $this->assertSame('Devoir : 6e', $titles($parent)[0]);
        $this->assertSame([], $titles($other));
        $this->sync($this->boss, ['notices' => [['uid' => 'n2', 'kind' => 'info', 'audience' => 'staff', 'title' => 'Réunion']]]);
        $this->assertSame([['Message de l\'école'], ['Message de l\'école'], ['Message de l\'école'], []], array_map($titles, [$prof, $colleague, $censeur, $other]));
        $this->sync($this->boss, ['notices' => [['uid' => 'n2', 'kind' => 'info', 'audience' => 'staff', 'title' => 'Réunion', 'deleted' => true, 'updatedAt' => $later(5)]]]);
        $this->assertSame([], $titles($colleague));

        // Inscriptions : regroupées par classe, pour ses enseignants, le censeur et la direction.
        foreach (['Ondo' => 'einscrite1', 'Zang' => 'einscrite2'] as $name => $uid) {
            $this->post("/api/app/places/schools/{$this->school->id}/students", ['uid' => $uid, 'class' => 'k6', 'last_name' => $name, 'first_name' => 'Marie', 'photo' => UploadedFile::fake()->image('moi.jpg', 200, 200)], ['Accept' => 'application/json'])->assertSuccessful();
        }
        foreach ([$this->boss, $censeur, $prof] as $who) {
            $this->assertSame('2 inscriptions en 6e', $titles($who)[0]);
        }
        $this->assertSame([], $titles($colleague));

        // Paiement : le parent, pas l'élève. Bulletin : les deux.
        $this->sync($this->boss, ['payments' => [['uid' => 'p1', 'student_uid' => 'a', 'amount' => 50000, 'paid_on' => $day, 'method' => 'especes', 'number' => 'R1']]])->assertJsonPath('rejected', []);
        $this->assertSame('Paiement reçu', $titles($parent)[0]);
        $this->assertNotContains('Paiement reçu', $titles($pupil));
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}/reports", ['class' => 'k6', 'term' => 1, 'action' => 'publish'])->assertOk();
        $this->assertSame(['Bulletin disponible', 'Bulletin disponible'], [$titles($parent)[0], $titles($pupil)[0]]);

        // Un enseignant retiré de l'école ne lit plus rien.
        $this->sync($this->boss, ['staff' => [['uid' => 't1', 'name' => 'M. Prof', 'deleted' => true, 'updatedAt' => $later(9)]]]);
        $this->assertSame([], $titles($prof));
    }

    public function test_homework_photos_follow_their_message(): void
    {
        $prof = $this->setUpSchool();
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $other = $this->register('060000005', 'Autre', ['invite' => $this->student('z')->parent_code]);
        $file = UploadedFile::fake()->image('devoir.jpg', 60, 80);
        $hash = sha1($file->get());
        $path = "/schools/{$this->school->id}/images/$hash";
        $send = fn (string $who, string $to) => $this->withToken($who)->post("/api/app$to", ['image' => $file], ['Accept' => 'application/json']);

        $send($prof, $path)->assertNotFound(); // aucun message ne la cite
        $devoir = ['uid' => 'n1', 'kind' => 'devoir', 'audience' => 'class', 'class_uid' => 'k6', 'title' => 'Page 12'];
        $this->sync($prof, ['notices' => [$devoir + ['images' => [$hash, 'pas-une-empreinte']]]])->assertJsonPath('rejected', [])->assertJsonPath('rows.notices.0.images', [$hash]);
        $send($prof, "/schools/{$this->school->id}/images/".str_repeat('0', 40))->assertNotFound();
        $send($prof, $path)->assertOk();

        $child = $this->api($parent, 'GET', '/family')->assertJsonPath('children.0.notices.0.images', [$hash])->json('children.0.id');
        $this->assertSame($file->get(), $this->api($parent, 'GET', "/family/$child/images/$hash")->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent());
        $theirs = $this->api($other, 'GET', '/family')->json('children.0.id');
        $this->api($other, 'GET', "/family/$theirs/images/$hash")->assertNotFound();
        $this->api($other, 'GET', "/family/$child/images/$hash")->assertNotFound();

        // Une ancienne version de l'application ne connaît pas les photos : elle ne les efface pas.
        $this->sync($prof, ['notices' => [['title' => 'Page 13', 'updatedAt' => now()->getTimestampMs() + 10] + $devoir]])->assertJsonPath('rows.notices.0.images', [$hash]);
        $this->assertSame(1, DB::table('images_messages')->count());
        $this->sync($prof, ['notices' => [$devoir + ['deleted' => true, 'updatedAt' => now()->getTimestampMs() + 20]]])->assertJsonPath('rejected', []);
        $this->assertSame(0, DB::table('images_messages')->count());
    }

    public function test_a_teacher_writes_the_program_of_his_courses(): void
    {
        $prof = $this->setUpSchool();
        $year = $this->school->year;
        $program = fn (string $course, array $more = []) => $more + ['uid' => "$course.$year", 'course_uid' => $course, 'year' => $year, 'chapters' => [['title' => ' Fractions ', 'term' => 1, 'done' => true], ['title' => '', 'term' => 2], ['title' => 'Angles', 'term' => 9]]];
        $this->sync($prof, ['programs' => [$program('cma'), $program('cfr'), $program('cma', ['uid' => 'autre'])]])
            ->assertJsonPath('rejected', [['table' => 'programs', 'uid' => "cfr.$year"], ['table' => 'programs', 'uid' => 'autre']])
            ->assertJsonPath('rows.programs.0.chapters', [['title' => 'Fractions', 'term' => 1, 'done' => true], ['title' => 'Angles', 'term' => 3, 'done' => false]]);
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $this->assertSame(['cma'], array_column($this->api($parent, 'GET', '/family')->json('children.0.programs'), 'course_uid'));
        $far = $this->register('060000005', 'Autre', ['invite' => $this->student('z')->parent_code]);
        $this->assertSame([], $this->api($far, 'GET', '/family')->json('children.0.programs'));
    }

    public function test_an_old_grade_needs_the_code_of_the_class(): void
    {
        $prof = $this->setUpSchool();
        $start = now()->getTimestampMs();
        $eval = ['uid' => 'v1', 'course_uid' => 'cma', 'term' => 1, 'title' => 'Devoir', 'max' => 20, 'weight' => 1];
        $grade = fn (float $value, int $minutes, array $more = []) => $more + ['uid' => 'v1.a', 'eval_uid' => 'v1', 'student_uid' => 'a', 'value' => $value, 'updatedAt' => $start + $minutes * 60_000];
        $value = fn () => (float) Grade::query()->where('uid', 'v1.a')->value('value');
        $this->sync($prof, ['evaluations' => [$eval], 'grades' => [$grade(8, 0)]])->assertJsonPath('rejected', []);

        $this->travel(50)->minutes();
        $this->sync($prof, ['grades' => [$grade(9, 50)]])->assertJsonPath('rejected', []);
        $this->travel(3)->hours();
        $refused = [['table' => 'grades', 'uid' => 'v1.a']];
        $this->sync($prof, ['grades' => [$grade(18, 200)]])->assertJsonPath('rejected', $refused);
        $this->sync($prof, ['grades' => [$grade(18, 200, ['code' => 'NFAUX'])]])->assertJsonPath('rejected', $refused);
        $this->sync($prof, ['grades' => [$grade(9, 200, ['deleted' => true])]])->assertJsonPath('rejected', $refused);
        $this->sync($prof, ['evaluations' => [['max' => 40] + $eval]])->assertJsonPath('rejected', [['table' => 'evaluations', 'uid' => 'v1']]);
        $this->sync($prof, ['evaluations' => [['deleted' => true] + $eval]])->assertJsonPath('rejected', [['table' => 'evaluations', 'uid' => 'v1']]);
        $this->assertSame(9.0, $value());

        // Sans changer les notes, et pour un élève pas encore noté, aucun code.
        $this->sync($prof, ['evaluations' => [['title' => 'Devoir 1'] + $eval], 'grades' => [['uid' => 'v1.b', 'student_uid' => 'b'] + $grade(12, 200)]])->assertJsonPath('rejected', []);

        $codes = array_column($this->sync($this->boss)->json('rows.classes'), 'grades_code', 'uid');
        $this->sync($prof, ['grades' => [$grade(18, 201, ['code' => $codes['k5']])]])->assertJsonPath('rejected', $refused);
        $this->sync($prof, ['grades' => [$grade(18, 201, ['code' => strtolower($codes['k6'])])]])->assertJsonPath('rejected', []);
        $this->assertSame(18.0, $value());

        $check = "/schools/{$this->school->id}/classes/k6/check";
        $this->api($prof, 'POST', $check, ['code' => 'NFAUX'])->assertUnprocessable();
        $this->api($prof, 'POST', $check, ['code' => $codes['k6']])->assertOk();
        $this->api($prof, 'POST', "/schools/{$this->school->id}/classes/k6/codes")->assertForbidden();
        $this->api($this->boss, 'POST', "/schools/{$this->school->id}/classes/k6/codes")->assertOk();
        $this->api($prof, 'POST', $check, ['code' => $codes['k6']])->assertUnprocessable();
        $this->travel(5)->hours();
        $this->sync($this->boss, ['grades' => [['updatedAt' => now()->getTimestampMs()] + $grade(17, 0)]])->assertJsonPath('rejected', []);
        $this->assertSame(17.0, $value());
    }

    public function test_the_censeur_sees_the_codes_and_changes_nothing(): void
    {
        $prof = $this->setUpSchool();
        $this->sync($this->boss, ['staff' => [['uid' => 't2', 'name' => 'M. Censeur', 'role' => 'censeur']]])->assertJsonPath('rejected', []);
        $censeur = $this->register('060000006', 'M. Censeur', ['invite' => Staff::query()->where('uid', 't2')->value('invite_code')]);

        $rows = $this->sync($censeur)->assertOk()->json('rows');
        $this->assertEqualsCanonicalizing(['k6', 'k5'], array_column($rows['classes'], 'uid'));
        $this->assertCount(4, $rows['students']);
        $this->assertNotContains(null, array_merge(array_column($rows['classes'], 'grades_code'), array_column($rows['students'], 'parent_code')));
        $this->assertSame([], $rows['payments']);
        $this->assertSame([], $rows['grades']);

        $theirs = $this->sync($prof)->json('rows');
        $this->assertArrayNotHasKey('grades_code', $theirs['classes'][0]);
        $this->assertArrayNotHasKey('parent_code', $theirs['students'][0]);

        $this->sync($censeur, ['classes' => [['uid' => 'k6', 'name' => 'Autre']], 'students' => [['uid' => 'a', 'last_name' => 'Autre', 'class_uid' => 'k6']]])->assertJsonCount(2, 'rejected');
        $this->api($censeur, 'POST', "/schools/{$this->school->id}/classes/k6/codes")->assertForbidden();
    }

    public function test_a_parent_sends_the_photo_of_his_child(): void
    {
        $prof = $this->setUpSchool();
        $parent = $this->register('060000003', 'Parent', ['invite' => $this->student('a')->parent_code]);
        $pupil = $this->register('060000004', 'Élève', ['invite' => $this->student('a')->student_code]);
        $other = $this->register('060000005', 'Autre', ['invite' => $this->student('z')->parent_code]);
        $child = $this->api($parent, 'GET', '/family')->json('children.0.id');
        $send = fn (string $who) => $this->withToken($who)->post("/api/app/family/$child/photo", ['photo' => UploadedFile::fake()->image('enfant.jpg', 300, 400)], ['Accept' => 'application/json']);

        $send($other)->assertNotFound();
        $send($pupil)->assertForbidden();
        $hash = $send($parent)->assertOk()->json('children.0.photo_hash');
        $this->assertNotNull($hash);
        $students = array_column($this->sync($prof)->json('rows.students'), 'photo_hash', 'uid');
        $this->assertSame($hash, $students['a']);
        $this->api($prof, 'GET', "/schools/{$this->school->id}/students/a/photo")->assertOk();
    }

    private function signup(string $class, string $last, string $first, string $uid = 'eabcdefgh1', array $more = [])
    {
        return $this->withHeaders(['Accept' => 'application/json'])->post("/api/app/places/schools/{$this->school->id}/students", $more + [
            'uid' => $uid, 'class' => $class, 'last_name' => $last, 'first_name' => $first, 'photo' => UploadedFile::fake()->image('moi.jpg', 300, 400),
        ]);
    }

    public function test_a_student_registers_alone_with_a_photo(): void
    {
        $prof = $this->setUpSchool();
        $list = $this->getJson("/api/app/places/schools/{$this->school->id}/classes")->assertOk();
        $this->assertSame([['uid' => 'k5', 'name' => '5e', 'level' => null], ['uid' => 'k6', 'name' => '6e', 'level' => null]], $list->json('classes'));
        $cursor = $this->sync($prof)->json('cursor');

        $code = $this->signup('k6', 'Nze', 'Prisca')->assertCreated()->assertJsonMissingPath('student')->json('code');
        $this->assertSame($this->student('eabcdefgh1')->student_code, $code);
        $this->signup('k6', 'Nze', 'Prisca')->assertCreated()->assertJsonPath('code', $code); // réponse perdue : le téléphone renvoie
        $this->postJson('/api/app/enter', ['code' => $code])->assertOk()->assertJsonPath('account.spaces.0.role', 'student');
        $this->assertSame(1, Student::query()->where('last_name', 'Nze')->count());

        $row = $this->sync($prof, [], $cursor, null)->json('rows.students');
        $row = collect($row)->firstWhere('uid', 'eabcdefgh1');
        $this->assertTrue($row['self_signup']);
        $this->assertNotNull($row['photo_hash']);
        $this->assertArrayNotHasKey('parent_code', $row);
        $this->withToken($prof)->get("/api/app/schools/{$this->school->id}/students/eabcdefgh1/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_a_registration_completes_the_list_of_the_school_without_duplicates(): void
    {
        $this->setUpSchool();
        $this->sync($this->boss, ['students' => [['uid' => 'd', 'class_uid' => 'k6', 'last_name' => 'MBA', 'first_name' => 'Aïcha']]])->assertOk();

        $this->signup('k6', 'Aicha', 'Mba')->assertCreated()->assertJsonPath('code', null); // nom et prénom inversés ; l'école remet le code elle-même
        $this->assertNotNull($this->student('d')->photo_hash);
        $this->assertFalse($this->student('d')->self_signup);
        $this->assertFalse(Student::query()->where('uid', 'eabcdefgh1')->exists());

        $hash = $this->student('d')->photo_hash;
        $this->signup('k6', 'Mba', 'Aïcha', 'eabcdefgh2')->assertStatus(422);
        $this->assertSame($hash, $this->student('d')->photo_hash, 'personne ne remplace la photo d\'un autre');
        $this->signup('k5', 'Mba', 'Aïcha', 'eabcdefgh3')->assertCreated(); // homonyme dans une autre classe
    }

    public function test_a_registration_is_refused_when_it_makes_no_sense(): void
    {
        $this->setUpSchool();
        $this->signup('inconnue', 'Nze', 'Prisca')->assertStatus(422);
        $this->signup('k6', '123', 'Prisca')->assertStatus(422);
        $this->signup('k6', 'Nze', 'Prisca', 'a')->assertStatus(422);
        $this->signup('k6', 'Nze', 'Prisca', 'eabcdefgh1', ['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422);

        $this->school->refresh()->update(['trial_started_at' => now()->subYear(), 'trial_days' => 1]);
        $this->signup('k6', 'Nze', 'Prisca')->assertStatus(422);
        $this->getJson("/api/app/places/schools/{$this->school->id}/classes")->assertStatus(422);
        $this->assertSame(4, Student::query()->count());
    }

    public function test_a_teacher_corrects_a_name_and_removes_a_false_registration(): void
    {
        $prof = $this->setUpSchool();
        $this->signup('k6', 'Nzz', 'Prisca')->assertCreated();
        $this->signup('k5', 'Autre', 'Classe', 'eabcdefgh2')->assertCreated();
        $me = 'eabcdefgh1';

        $this->sync($prof, ['students' => [['uid' => $me, 'class_uid' => 'k5', 'last_name' => 'Nzé', 'first_name' => 'Prisca', 'matricule' => 'X', 'parent_phone' => '060000003']]])->assertJsonPath('rejected', []);
        $student = $this->student($me);
        $this->assertSame(['Nzé', 'k6', null, null, true], [$student->last_name, $student->class_uid, $student->matricule, $student->parent_phone, $student->self_signup]);

        $rejected = fn (string $uid, bool $deleted) => $this->sync($prof, ['students' => [['uid' => $uid, 'last_name' => 'Zzz', 'deleted' => $deleted]]])->json('rejected.0.uid');
        $this->assertSame('eabcdefgh2', $rejected('eabcdefgh2', false), 'pas sa classe');
        $this->assertSame('a', $rejected('a', true), 'inscrit par l\'école');
        $this->assertSame('nouveau', $rejected('nouveau', false), 'il n\'inscrit pas lui-même');

        $this->sync($prof, $this->eval('v1', 'cma', [$me => 12]))->assertJsonPath('rejected', []);
        $this->assertSame($me, $rejected($me, true), 'déjà noté');
        Grade::query()->where('student_uid', $me)->update(['deleted' => true]);
        $this->assertNull($rejected($me, true));
        $this->assertTrue($this->student($me)->deleted);
        $this->assertSame(0, DB::table('photos_eleves')->where('student_id', $student->id)->count());
    }

    public function test_the_console_shows_statistics_and_exports_them(): void
    {
        $prof = $this->setUpSchool();
        $this->sync($prof, $this->eval('v1', 'cma', ['a' => 12, 'b' => 8]))->assertJsonPath('rejected', []);
        $day = $this->school->refresh()->yearStart();
        foreach ([['a', 'absence', true], ['a', 'retard', false], ['b', 'absence', false]] as $i => [$student, $kind, $justified]) {
            Absence::query()->create(['school_id' => $this->school->id, 'uid' => 'x'.$i, 'student_uid' => $student, 'class_uid' => 'k6', 'day' => $day, 'slot' => 'M', 'kind' => $kind, 'justified' => $justified]);
        }
        $this->get('/gestion/statistiques')->assertRedirect('/gestion/connexion');
        $this->actingAs(User::factory()->create());
        $statistics = app(StatisticsService::class);

        $result = $statistics->classes($this->school, 1);
        $row = collect($result['sheet']['rows'])->firstWhere(0, '6e');
        $this->assertSame([3, 2, 1, 1, 10.0, 50.0], [$row[1], $row[4], $row[5], $row[6], $row[7], $row[8]]);
        $this->assertSame(10.0, $statistics->classes($this->school, null)['summary']['average']);
        $this->get('/gestion/statistiques')->assertOk()->assertSee($this->school->name);
        $this->get("/gestion/statistiques?ecole={$this->school->id}")->assertOk()->assertSee('Relevés de notes');
        $this->get("/gestion/statistiques?ecole={$this->school->id}&classe=k6&periode=1")->assertOk()->assertSee('Abessole')->assertDontSee('Zue');

        foreach (['statistiques', 'absences', 'notes', 'bulletins', 'eleves'] as $type) {
            foreach (['', '&classe=k6', '&classe=k6&periode=1', '&periode=2', '&classe=k5'] as $choice) {
                $this->assertStringStartsWith('PK', $this->get("/gestion/statistiques/$type/excel?ecole={$this->school->id}$choice")->assertOk()->getContent());
                $this->get("/gestion/statistiques/$type/pdf?ecole={$this->school->id}$choice")->assertOk();
            }
        }
        $this->get("/gestion/statistiques/bulletins/pdf?ecole={$this->school->id}&classe=k6&periode=1")->assertSee('Abessole')->assertSee('12,00')->assertSee('Aperçu, non publié')->assertDontSee('Coumba');
        $this->get('/gestion/statistiques/statistiques/excel')->assertOk();
        $this->get('/gestion/statistiques/absences/excel')->assertNotFound();
        $directory = School::query()->create(['name' => 'École du répertoire', 'year' => $this->school->year, 'trial_started_at' => now()]);
        $this->get("/gestion/statistiques?ecole={$directory->id}")->assertNotFound();
    }

    public function test_the_console_opens_the_record_of_a_student(): void
    {
        $prof = $this->setUpSchool();
        $this->sync($prof, $this->eval('v1', 'cma', ['a' => 12, 'b' => 8]))->assertJsonPath('rejected', []);
        Absence::query()->create(['school_id' => $this->school->id, 'uid' => 'x1', 'student_uid' => 'a', 'class_uid' => 'k6', 'day' => $this->school->refresh()->yearStart(), 'slot' => 'M', 'kind' => 'absence', 'reason' => 'Fièvre']);
        $url = "/gestion/ecoles/{$this->school->id}/eleves/a";
        $this->get($url)->assertRedirect('/gestion/connexion');
        $this->actingAs(User::factory()->create());

        $this->get("/gestion/ecoles/{$this->school->id}/donnees/eleves")->assertOk()->assertSee($url);
        $this->get("/gestion/statistiques?ecole={$this->school->id}&classe=k6")->assertOk()->assertSee($url);
        $this->get($url)->assertOk()->assertSee('Abessole')->assertSee($this->student('a')->student_code);
        $this->get("$url?onglet=carte")->assertOk()->assertSee('CARTE SCOLAIRE');
        $this->get("$url?onglet=bulletins")->assertOk()->assertSee('12,00')->assertSee('1 / 2');
        $this->get("$url?onglet=notes")->assertOk()->assertSee('Maths');
        $this->get("$url?onglet=absences")->assertOk()->assertSee('Fièvre');
        $this->get("$url/bulletins/pdf?annee={$this->school->year}&periode=1")->assertOk()->assertSee('Abessole')->assertDontSee('Biyoghe');
        foreach (['bulletins', 'notes', 'absences'] as $type) {
            $this->assertStringStartsWith('PK', $this->get("$url/$type/excel")->assertOk()->getContent());
            $this->get("$url/$type/pdf")->assertOk();
        }
        $this->get("$url/photo")->assertNotFound();
        $other = School::query()->create(['name' => 'Autre école', 'year' => $this->school->year, 'trial_started_at' => now()]);
        $this->get("/gestion/ecoles/{$other->id}/eleves/a")->assertNotFound();
    }
}
