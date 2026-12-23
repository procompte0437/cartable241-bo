<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Absences et retards à annoncer sur le téléphone des parents, même application fermée. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alertes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('comptes')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('eleves')->cascadeOnDelete();
            $table->string('absence_uid', 100);
            $table->string('kind', 10)->nullable(); // absence, retard, ou null : élève présent finalement
            $table->string('title', 80);
            $table->string('body', 300);
            $table->timestamp('sent_at')->nullable(); // premier téléphone qui l'a reçue
            $table->timestamps();
            $table->index(['account_id', 'id']);
            $table->index(['student_id', 'absence_uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alertes');
    }
};
