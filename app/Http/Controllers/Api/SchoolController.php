<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\City;
use App\Models\Course;
use App\Models\Evaluation;
use App\Models\Fee;
use App\Models\Payment;
use App\Models\Report;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Services\AccountService;
use App\Services\GradeLockService;
use App\Services\ImageService;
use App\Services\ReportService;
use App\Services\SiblingService;
use App\Services\StudentPhotoService;
use App\Services\SyncService;
use App\Services\YearService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Espace école : direction et enseignants. */
class SchoolController extends Controller
{
    public function sync(Request $request, SyncService $sync, AccountService $accounts): JsonResponse
    {
        $request->validate([
            'since' => ['nullable', 'integer', 'min:0'],
            'scope' => ['nullable', 'string', 'max:40'],
            'changes' => ['nullable', 'array'],
            'device' => ['nullable', 'string', 'max:120'],
        ]);
        $account = $this->account($request);

        $out = $sync->sync($this->school($request), $this->staff($request), (array) $request->input('changes', []), (int) $request->input('since', 0), $request->input('scope'));
        $account->forceFill(['last_sync_at' => now(), 'last_device' => $request->input('device') ?? $account->last_device])->save();

        return response()->json($out + ['account' => $accounts->payload($account)]);
    }

    public function update(Request $request, AccountService $accounts): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:60'],
            'city_id' => ['nullable', 'integer', 'exists:villes,id'],
            'phone' => ['nullable', 'string', 'max:30'],
            'head' => ['nullable', 'string', 'max:60'],
            'year' => ['required', 'regex:/^\d{4}-\d{4}$/'],
            'terms' => ['required', 'in:2,3'],
            'term_starts' => ['nullable', 'array'],
            'term_starts.*' => ['required', 'date_format:Y-m-d'],
        ], ['year.regex' => 'L\'année doit s\'écrire 2026-2027.', 'term_starts.*' => 'Indiquez le début de chaque période.']);
        $school = $this->school($request);
        if ($data['year'] !== $school->year) {
            $used = collect([Evaluation::class, Report::class, Fee::class, Payment::class])
                ->contains(fn ($m) => $m::query()->where('school_id', $school->id)->where('year', $school->year)->where('deleted', false)->exists());
            abort_if($used, 422, 'Cette année a déjà des notes ou des frais. Utilisez « Passage d\'année ».');
        }
        if (isset($data['term_starts'])) {
            $first = (int) substr($data['year'], 0, 4);
            $all = [$first.'-08-01', ...array_values($data['term_starts']), ($first + 1).'-08-01'];
            $sorted = array_values(array_unique($all));
            sort($sorted);
            abort_if(count($data['term_starts']) !== $data['terms'] - 1 || $sorted !== $all, 422, 'Les dates des périodes doivent se suivre, dans l\'année '.$data['year'].'.');
        } elseif ((int) $data['terms'] !== $school->terms || $data['year'] !== $school->year) {
            $data['term_starts'] = null;
        } else {
            unset($data['term_starts']);
        }
        $school->update(City::fields($data) + $data);

        return response()->json(['account' => $accounts->payload($this->account($request))]);
    }

    /** Passage à l'année suivante, avec la nouvelle classe de chaque élève. */
    public function nextYear(Request $request, YearService $years, AccountService $accounts): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'string', 'max:9'],
            'moves' => ['present', 'array'],
            'moves.*' => ['required', 'string', 'max:40'],
            'copy_fees' => ['boolean'],
        ]);
        $years->next($this->school($request), $data['from'], $data['moves'], (bool) ($data['copy_fees'] ?? false));

        return response()->json(['account' => $accounts->payload($this->account($request)->fresh())]);
    }

    /** Aperçu, publication ou retrait des bulletins d'une classe. */
    public function reports(Request $request, ReportService $reports): JsonResponse
    {
        $data = $request->validate([
            'class' => ['required', 'string', 'max:40'],
            'term' => ['required', 'integer', 'min:1', 'max:3'],
            'action' => ['required', 'in:preview,publish,unpublish'],
        ]);
        $school = $this->school($request);
        abort_if($data['term'] > $school->terms, 422, 'Période inconnue.');

        return match ($data['action']) {
            'publish' => response()->json(['published' => $reports->publish($school, $data['class'], (int) $data['term'])]),
            'unpublish' => tap(response()->json(['published' => 0]), fn () => $reports->unpublish($school, $data['class'], (int) $data['term'])),
            default => response()->json(['reports' => $reports->compute($school, $data['class'], (int) $data['term'])]),
        };
    }

    /** Nouveaux codes : les comptes rattachés avec les anciens perdent l'accès. */
    public function renewCodes(Request $request, int $school, string $type, string $uid): JsonResponse
    {
        DB::transaction(function () use ($school, $type, $uid) {
            $locked = School::query()->lockForUpdate()->findOrFail($school);
            if ($type === 'students') {
                $record = Student::query()->where('school_id', $school)->where('uid', $uid)->where('deleted', false)->firstOrFail();
                // Le code d'un frère ou d'une sœur ouvre aussi cet élève : toute la famille change de code parent.
                foreach (app(SiblingService::class)->family($record)->where('id', '!=', $record->id) as $sibling) {
                    $sibling->links()->where('relation', 'parent')->delete();
                    $sibling->forceFill(['parent_code' => AccountService::inviteCode('P'), 'parents' => 0, 'rev' => ++$locked->rev])->save();
                }
                $record->links()->delete();
                $record->forceFill(['parent_code' => AccountService::inviteCode('P'), 'student_code' => AccountService::inviteCode('S'), 'parents' => 0, 'has_account' => false]);
            } elseif ($type === 'classes') {
                $record = SchoolClass::query()->where('school_id', $school)->where('uid', $uid)->where('deleted', false)->firstOrFail();
                $record->forceFill(['grades_code' => AccountService::inviteCode('N')]);
            } else {
                abort_if($uid === 'owner', 422, 'Le créateur de l\'école garde son accès.');
                $record = Staff::query()->where('school_id', $school)->where('uid', $uid)->where('deleted', false)->firstOrFail();
                $record->forceFill(['account_id' => null, 'invite_code' => AccountService::inviteCode('E')]);
            }
            $record->rev = ++$locked->rev;
            $record->save();
            $locked->save();
        });

        return response()->json(['message' => 'Codes renouvelés.']);
    }

    /** L'enseignant sait tout de suite si le code est bon ; sans internet, il est vérifié à l'envoi des notes. */
    public function checkGradesCode(Request $request, GradeLockService $locks, int $school, string $uid): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        abort_unless($locks->matches($school, $uid, $data['code']), 422, 'Ce code n\'est pas celui de la classe.');

        return response()->json(['message' => 'Code accepté.']);
    }

    public function uploadPhoto(Request $request, StudentPhotoService $photos, int $school, string $uid): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'image', 'max:8192']]);

        return response()->json(['photo_hash' => $photos->store($school, $uid, $request->file('photo')->getPathname())]);
    }

    public function photo(Request $request, int $school, string $uid): Response
    {
        $student = Student::query()->where('school_id', $school)->where('uid', $uid)->where('deleted', false)->firstOrFail();
        $me = $this->staff($request);
        abort_unless($me->isDirection() || $me->isCenseur() || Course::query()->where('school_id', $school)->where('deleted', false)
            ->where('staff_uid', $me->uid)->where('class_uid', $student->class_uid)->exists(), 404);

        return self::photoResponse($student);
    }

    /** Photo jointe à un devoir ou à un message : envoyée après lui, dès qu'il y a internet. */
    public function uploadImage(Request $request, SyncService $sync, ImageService $images, int $school, string $hash): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'max:1500']]);
        $images->store($sync->noticesFor($this->school($request), $this->staff($request)), $school, $hash, (string) $request->file('image')->get());

        return response()->json(['hash' => $hash]);
    }

    public function image(Request $request, SyncService $sync, ImageService $images, int $school, string $hash): Response
    {
        return $images->response($sync->noticesFor($this->school($request), $this->staff($request)), $school, $hash);
    }

    public static function photoResponse(Student $student): Response
    {
        $data = DB::table('photos_eleves')->where('student_id', $student->id)->value('data');
        abort_if(! $data, 404);

        return response(base64_decode($data), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    private function account(Request $request): Account
    {
        return $request->attributes->get('account');
    }

    private function staff(Request $request): Staff
    {
        return $request->attributes->get('staff');
    }

    private function school(Request $request): School
    {
        return $request->attributes->get('school');
    }
}
