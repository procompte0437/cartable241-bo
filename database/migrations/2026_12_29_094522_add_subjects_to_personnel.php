<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Matières d'un enseignant, choisies à son inscription, avant même qu'il ait des classes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personnel', fn (Blueprint $table) => $table->json('subject_uids')->nullable());
    }

    public function down(): void
    {
        Schema::table('personnel', fn (Blueprint $table) => $table->dropColumn('subject_uids'));
    }
};
