<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\City;
use App\Models\Grade;
use App\Models\Province;
use App\Models\School;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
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
        $this->postJson('/api/app/register', ['code' => '1111', 'code_confirmation' => '1111', 'school' => ['name' => 'E']] + $base)->assertStatus(422);
        $this->assertSame(1, Account::query()->count(), 'un échec ne doit laisser aucun compte');
    }

    public function test_a_weak_code_is_accepted(): void
    {
        $this->postJson('/api/app/register', ['phone' => '060000009', 'name' => 'X', 'code' => '111111', 'code_confirmation' => '111111', 'school' => ['name' => 'E']])->assertCreated();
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
        $this->get('/gestion/ecoles?statut=repertoire')->assertOk()->assertSee('Non inscrite');
        $entry = School::query()->where('name', 'Lycée National Léon Mba')->firstOrFail();
        $this->get("/gestion/ecoles/{$entry->id}")->assertOk()->assertSee('Estuaire');

        $this->travel(200)->days(); // l'essai part de l'inscription, pas du chargement
        $this->register('060000077', 'Proviseur', ['school' => ['name' => 'lycee national leon mba', 'city' => 'Libreville']]);
        $this->assertSame($count, School::query()->count());
        $this->assertSame('essai', $entry->refresh()->status());
        $this->assertSame(1, $entry->staff()->count());

        // Une école déjà ouverte ne se reprend pas et ne se crée pas en double.
        $other = ['phone' => '060000078', 'name' => 'Autre', 'code' => '241241', 'code_confirmation' => '241241'];
        $this->postJson('/api/app/register', $other + ['school' => ['name' => 'Lycée National Léon Mba', 'city' => 'Libreville']])->assertStatus(422);
        $this->postJson('/api/app/register', $other + ['school' => ['id' => $entry->id]])->assertStatus(422);
        $this->assertFalse(Account::query()->where('phone', '060000078')->exists());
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

        // Absente de la liste : elle est créée, puis apparaît comme prise.
        $this->api($token, 'POST', '/schools', ['name' => 'École Toute Neuve', 'city_id' => $city->id])->assertOk();
        $this->assertSame($count + 1, School::query()->count());
        $this->assertTrue($list()->firstWhere('name', 'École Toute Neuve')['taken']);
        $this->api($token, 'POST', '/schools', ['id' => $pick['id']])->assertStatus(422);
        $this->api($token, 'POST', '/schools', [])->assertStatus(422);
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
        $this->postJson('/api/app/register', ['phone' => '060000081', 'name' => 'X', 'code' => '241241', 'code_confirmation' => '241241', 'school' => ['name' => 'Y', 'city_id' => 99999]])->assertStatus(422);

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
        $this->assertSame([], $read($pupil, 0)->json('alerts'));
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

        $this->signup('k6', 'Nze', 'Prisca')->assertCreated()->assertJsonMissingPath('student');
        $this->signup('k6', 'Nze', 'Prisca')->assertCreated(); // réponse perdue : le téléphone renvoie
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

        $this->signup('k6', 'Aicha', 'Mba')->assertCreated(); // nom et prénom inversés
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
}
