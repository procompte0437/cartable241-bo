<?php

use App\Services\AccountService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * On entre avec le code seul : un compte n'a plus forcément de numéro, et le code du personnel reste valable.
 * L'élève garde ses classes année par année, et chaque note garde ses anciennes valeurs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comptes', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->change();
            $table->string('code_hash')->nullable()->change();
        });
        Schema::table('jetons_connexion', function (Blueprint $table) {
            $table->json('scope')->nullable(); // vide : tout le compte ; sinon seulement ce que le code a ouvert
        });
        Schema::table('eleves', function (Blueprint $table) {
            $table->json('class_history')->nullable();
        });
        Schema::table('notes', function (Blueprint $table) {
            $table->json('history')->nullable();
        });

        foreach (DB::table('ecoles')->where('rev', '>', 0)->get(['id', 'year', 'rev']) as $school) {
            $rev = $school->rev + 1;
            foreach (DB::table('personnel')->where('school_id', $school->id)->where('deleted', false)->whereNull('invite_code')->pluck('id') as $id) {
                DB::table('personnel')->where('id', $id)->update(['invite_code' => AccountService::inviteCode('E'), 'rev' => $rev]);
            }
            $this->fillHistory($school->id, $school->year, $rev);
            DB::table('ecoles')->where('id', $school->id)->update(['rev' => $rev]);
        }
    }

    /** Les années passées se retrouvent dans les bulletins ; l'année en cours, dans la classe actuelle. */
    private function fillHistory(int $school, string $year, int $rev): void
    {
        $classes = DB::table('classes')->where('school_id', $school)->pluck('name', 'uid');
        $past = DB::table('bulletins')->where('school_id', $school)->where('deleted', false)->where('year', '!=', $year)
            ->orderBy('year')->orderBy('term')->get(['student_uid', 'year', 'class_uid'])->groupBy('student_uid');
        foreach (DB::table('eleves')->where('school_id', $school)->where('deleted', false)->get(['id', 'uid', 'class_uid', 'created_at']) as $student) {
            $rows = ($past[$student->uid] ?? collect())->unique(fn ($r) => $r->year.$r->class_uid)
                ->map(fn ($r) => ['year' => $r->year, 'class_uid' => $r->class_uid, 'class' => $classes[$r->class_uid] ?? null, 'at' => null])->values()->all();
            if ($student->class_uid !== null) {
                $rows[] = ['year' => $year, 'class_uid' => $student->class_uid, 'class' => $classes[$student->class_uid] ?? null, 'at' => $rows === [] ? substr((string) $student->created_at, 0, 10) : null];
            }
            if ($rows !== []) {
                DB::table('eleves')->where('id', $student->id)->update(['class_history' => json_encode($rows), 'rev' => $rev]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('notes', fn (Blueprint $table) => $table->dropColumn('history'));
        Schema::table('eleves', fn (Blueprint $table) => $table->dropColumn('class_history'));
        Schema::table('jetons_connexion', fn (Blueprint $table) => $table->dropColumn('scope'));
        // Les comptes sans numéro restent : les colonnes gardent le droit d'être vides.
    }
};
