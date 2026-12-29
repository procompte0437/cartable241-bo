<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Absence;
use App\Models\Account;
use App\Models\School;
use App\Models\StudentLink;
use App\Services\AccountService;
use App\Services\AlertService;
use App\Services\FamilyService;
use App\Services\ImageService;
use App\Services\StudentPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Espace des parents et des élèves. */
class FamilyController extends Controller
{
    public function __construct(private FamilyService $family, private AccountService $accounts) {}

    public function show(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $account->forceFill(['last_sync_at' => now()])->save();

        return response()->json(['children' => $this->family->snapshot($account), 'account' => $this->accounts->payload($account)]);
    }

    /** Liste des notifications, gardée par l'application pour être relue hors ligne. */
    public function notifications(Request $request, AlertService $alerts): JsonResponse
    {
        return response()->json(['notifications' => $alerts->recent($this->account($request))]);
    }

    /** Nouveautés à annoncer sur le téléphone, même quand l'application est fermée. */
    public function alerts(Request $request, AlertService $alerts): JsonResponse
    {
        $data = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);

        return response()->json($alerts->since($this->account($request), isset($data['after']) ? (int) $data['after'] : null));
    }

    /** Un parent explique une absence ; c'est la direction qui la justifie ensuite. */
    public function reason(Request $request, int $student, int $absence): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'Écrivez le motif.']);
        $link = $this->link($request, $student);
        abort_if($link->relation !== 'parent', 403, 'Seul un parent peut expliquer une absence.');

        DB::transaction(function () use ($link, $absence, $data) {
            $school = School::query()->lockForUpdate()->findOrFail($link->student->school_id);
            $row = Absence::query()->where('school_id', $school->id)->where('student_uid', $link->student->uid)->where('deleted', false)->findOrFail($absence);
            $row->forceFill(['parent_reason' => trim($data['reason']), 'rev' => ++$school->rev])->save();
            $school->save();
            app(AlertService::class)->reasonGiven($school, $row, $link->student);
        });

        return $this->show($request);
    }

    /** Le parent photographie son enfant ; la photo arrive dans la liste d'appel des enseignants. */
    public function uploadPhoto(Request $request, StudentPhotoService $photos, int $student): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'image', 'max:8192']]);
        $link = $this->link($request, $student);
        abort_if($link->relation !== 'parent', 403, 'Seul un parent peut envoyer la photo.');
        $photos->store($link->student->school_id, $link->student->uid, $request->file('photo')->getPathname());

        return $this->show($request);
    }

    public function photo(Request $request, int $student): Response
    {
        return SchoolController::photoResponse($this->link($request, $student)->student);
    }

    /** Photo jointe à un devoir ou à un message. */
    public function image(Request $request, ImageService $images, int $student, string $hash): Response
    {
        $child = $this->link($request, $student)->student;

        return $images->response($this->family->notices($child), $child->school_id, $hash);
    }

    public function unlink(Request $request, int $student): JsonResponse
    {
        $this->accounts->unlink($this->link($request, $student));

        return $this->show($request);
    }

    private function link(Request $request, int $student): StudentLink
    {
        return $this->family->linked($this->account($request), $student) ?? abort(404);
    }

    private function account(Request $request): Account
    {
        return $request->attributes->get('account');
    }
}
