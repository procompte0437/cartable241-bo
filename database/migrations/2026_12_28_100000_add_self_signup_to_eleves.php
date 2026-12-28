<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Élève qui s'est inscrit lui-même avec sa photo : son enseignant peut retirer une fausse inscription. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eleves', fn (Blueprint $table) => $table->boolean('self_signup')->default(false));
    }

    public function down(): void
    {
        Schema::table('eleves', fn (Blueprint $table) => $table->dropColumn('self_signup'));
    }
};
