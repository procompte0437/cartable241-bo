<?php

namespace App\Services;

use App\Models\School;
use App\Models\Student;
use App\Support\Thumbnail;
use Illuminate\Support\Facades\DB;

/** Photo d'un élève, envoyée par la direction, par un de ses parents ou par l'élève quand il s'inscrit. */
class StudentPhotoService
{
    /** Enregistre la photo et renvoie son empreinte ; les téléphones de l'école la reçoivent à leur prochaine synchronisation. */
    public function store(int $schoolId, string $studentUid, string $path): string
    {
        $binary = Thumbnail::make($path);
        abort_if($binary === null, 422, 'Image illisible.');

        return DB::transaction(function () use ($schoolId, $studentUid, $binary) {
            $school = School::query()->lockForUpdate()->findOrFail($schoolId);
            $student = Student::query()->where('school_id', $schoolId)->where('uid', $studentUid)->where('deleted', false)->firstOrFail();
            DB::table('photos_eleves')->updateOrInsert(['student_id' => $student->id], ['data' => base64_encode($binary)]);
            $student->forceFill(['photo_hash' => sha1($binary), 'rev' => ++$school->rev])->save();
            $school->save();

            return $student->photo_hash;
        });
    }
}
