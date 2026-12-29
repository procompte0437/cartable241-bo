<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Une personne désactivée garde son code, ses classes et ses notes, mais n'entre plus dans l'école. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personnel', fn (Blueprint $table) => $table->boolean('disabled')->default(false));
    }

    public function down(): void
    {
        Schema::table('personnel', fn (Blueprint $table) => $table->dropColumn('disabled'));
    }
};
