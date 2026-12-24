<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Parent de chaque élève : son numéro relie les frères et sœurs, qu'un seul code parent ouvre ensemble. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eleves', function (Blueprint $table) {
            $table->string('parent_name', 60)->nullable();
            $table->string('parent_phone', 30)->nullable();
            $table->string('parent_key', 20)->nullable(); // numéro sans espaces ni indicatif
            $table->index(['school_id', 'parent_key']);
        });
        Schema::table('liens_eleves', fn (Blueprint $table) => $table->boolean('auto')->default(false)); // obtenu par un frère ou une sœur
    }

    public function down(): void
    {
        Schema::table('liens_eleves', fn (Blueprint $table) => $table->dropColumn('auto'));
        Schema::table('eleves', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'parent_key']);
            $table->dropColumn(['parent_name', 'parent_phone', 'parent_key']);
        });
    }
};
