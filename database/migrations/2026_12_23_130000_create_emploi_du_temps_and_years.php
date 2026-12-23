<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Emploi du temps, dates des périodes, et année scolaire sur les évaluations et les bulletins pour garder les années passées. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emploi_du_temps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained('ecoles')->cascadeOnDelete();
            $table->string('uid', 100);
            $table->string('course_uid', 40);
            $table->unsignedTinyInteger('weekday');        // 1 = lundi … 6 = samedi
            $table->string('starts_at', 5);
            $table->string('ends_at', 5);
            $table->string('room', 30)->nullable();
            $table->boolean('deleted')->default(false);
            $table->unsignedBigInteger('client_updated_at')->default(0);
            $table->unsignedBigInteger('rev')->default(0);
            $table->timestamps();
            $table->unique(['school_id', 'uid']);
            $table->index(['school_id', 'rev']);
        });

        Schema::table('ecoles', fn (Blueprint $table) => $table->json('term_starts')->nullable()); // début de la 2e puis de la 3e période
        Schema::table('evaluations', fn (Blueprint $table) => $table->string('year', 9)->nullable());
        Schema::table('bulletins', fn (Blueprint $table) => $table->string('year', 9)->nullable());
        Schema::table('frais', fn (Blueprint $table) => $table->string('student_uid', 40)->nullable()); // reste d'une année passée, pour un seul élève

        foreach (DB::table('ecoles')->whereNotNull('owner_id')->get(['id', 'year']) as $school) {
            DB::table('evaluations')->where('school_id', $school->id)->update(['year' => $school->year]);
            DB::table('bulletins')->where('school_id', $school->id)->update(['year' => $school->year]);
        }
    }

    public function down(): void
    {
        Schema::table('frais', fn (Blueprint $table) => $table->dropColumn('student_uid'));
        Schema::table('bulletins', fn (Blueprint $table) => $table->dropColumn('year'));
        Schema::table('evaluations', fn (Blueprint $table) => $table->dropColumn('year'));
        Schema::table('ecoles', fn (Blueprint $table) => $table->dropColumn('term_starts'));
        Schema::dropIfExists('emploi_du_temps');
    }
};
