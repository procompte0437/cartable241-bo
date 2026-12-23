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
use Illuminate\Routing\Middleware\ThrottleRequests;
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
        $this->postJson('/api/app/register', ['code' => '111111', 'code_confirmation' => '111111', 'school' => ['name' => 'E']] + $base)->assertStatus(422);
        $this->assertSame(1, Account::query()->count(), 'un échec ne doit laisser aucun compte');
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

        $this->register('060000078', 'Autre', ['school' => ['name' => 'Lycée National Léon Mba', 'city' => 'Libreville']]);
        $this->assertSame($count + 1, School::query()->count()); // une fiche prise ne se reprend pas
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
}
