<?php

namespace App\Services;

use App\Models\Notice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Photos jointes aux devoirs et messages.
 *
 * Le téléphone les réduit et les nomme par leur empreinte (sha1). Le message part avec ces
 * empreintes, puis chaque photo suit dès qu'il y a internet : on peut donc donner un devoir hors ligne.
 */
class ImageService
{
    public const MAX_BYTES = 1_500_000;

    /** Une photo n'est gardée que si un des messages donnés la cite. */
    public function store(Builder $notices, int $schoolId, string $hash, string $binary): void
    {
        abort_unless($this->cited($notices, $hash), 404, 'Ce message n\'existe plus.');
        $info = strlen($binary) <= self::MAX_BYTES ? @getimagesizefromstring($binary) : false;
        abort_if(! $info || $info[2] !== IMAGETYPE_JPEG || sha1($binary) !== $hash, 422, 'Image illisible.');
        DB::table('images_messages')->insertOrIgnore([
            'school_id' => $schoolId, 'hash' => $hash, 'data' => base64_encode($binary), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function response(Builder $notices, int $schoolId, string $hash): Response
    {
        abort_unless($this->cited($notices, $hash), 404);
        $data = DB::table('images_messages')->where('school_id', $schoolId)->where('hash', $hash)->value('data');
        abort_if(! $data, 404);

        return response(base64_decode($data), 200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * Efface les photos qu'aucun message de l'école ne cite plus.
     *
     * @param  string[]  $hashes
     */
    public function prune(int $schoolId, array $hashes): void
    {
        foreach ($hashes as $hash) {
            if (! $this->cited(Notice::query()->where('school_id', $schoolId)->where('deleted', false), $hash)) {
                DB::table('images_messages')->where('school_id', $schoolId)->where('hash', $hash)->delete();
            }
        }
    }

    private function cited(Builder $notices, string $hash): bool
    {
        return $notices->whereJsonContains('images', $hash)->exists();
    }
}
