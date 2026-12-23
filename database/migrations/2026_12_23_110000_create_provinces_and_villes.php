<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Référentiels : les provinces contiennent les villes, et chaque école est rattachée à une ville. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provinces', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->timestamps();
        });

        Schema::create('villes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id')->constrained('provinces')->restrictOnDelete();
            $table->string('name', 60);
            $table->timestamps();
            $table->unique(['province_id', 'name']);
        });

        // « city » garde le nom affiché sur les téléphones et les bulletins, tenu à jour depuis le référentiel.
        Schema::table('ecoles', function (Blueprint $table) {
            $table->foreignId('city_id')->nullable()->constrained('villes')->restrictOnDelete();
            $table->index('city_id');
        });
    }

    public function down(): void
    {
        Schema::table('ecoles', function (Blueprint $table) {
            $table->dropForeign(['city_id']);
            $table->dropIndex(['city_id']);
            $table->dropColumn('city_id');
        });
        Schema::dropIfExists('villes');
        Schema::dropIfExists('provinces');
    }
};
