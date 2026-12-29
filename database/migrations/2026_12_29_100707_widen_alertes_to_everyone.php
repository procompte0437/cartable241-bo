<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Les alertes ne sont plus réservées aux absences ni aux parents : notes, inscriptions, appels, messages… */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alertes', function (Blueprint $table) {
            $table->renameColumn('absence_uid', 'topic');
        });
        Schema::table('alertes', function (Blueprint $table) {
            $table->string('topic', 200)->change();
            $table->foreignId('student_id')->nullable()->change(); // vide : alerte du personnel
            $table->foreignId('school_id')->nullable()->constrained('ecoles')->cascadeOnDelete();
            $table->string('target', 40)->nullable(); // classe à ouvrir
            $table->index(['school_id', 'topic']);
        });
        DB::table('alertes')->update(['school_id' => DB::raw('(select school_id from eleves where eleves.id = alertes.student_id)')]);
    }

    public function down(): void
    {
        DB::table('alertes')->whereNull('student_id')->delete();
        Schema::table('alertes', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'topic']);
            $table->dropConstrainedForeignId('school_id');
            $table->dropColumn('target');
            $table->foreignId('student_id')->nullable(false)->change();
        });
        Schema::table('alertes', function (Blueprint $table) {
            $table->renameColumn('topic', 'absence_uid');
        });
    }
};
