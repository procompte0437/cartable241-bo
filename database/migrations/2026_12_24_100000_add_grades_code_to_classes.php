<?php

use App\Services\AccountService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Code de chaque classe, demandé à un enseignant pour changer une note déjà enregistrée. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classes', fn (Blueprint $table) => $table->string('grades_code', 12)->nullable());

        foreach (DB::table('classes')->where('deleted', false)->orderBy('id')->get(['id', 'school_id']) as $class) {
            DB::table('ecoles')->where('id', $class->school_id)->increment('rev'); // les téléphones doivent recevoir le code
            DB::table('classes')->where('id', $class->id)->update([
                'grades_code' => AccountService::inviteCode('N'),
                'rev' => DB::table('ecoles')->where('id', $class->school_id)->value('rev'),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('classes', fn (Blueprint $table) => $table->dropColumn('grades_code'));
    }
};
