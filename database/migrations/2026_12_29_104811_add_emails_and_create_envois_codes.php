<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** E-mail des parents et du personnel, et suivi des codes envoyés par SMS et par e-mail. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personnel', fn (Blueprint $table) => $table->string('email', 120)->nullable());
        Schema::table('eleves', fn (Blueprint $table) => $table->string('parent_email', 120)->nullable());

        // Ni numéro, ni adresse, ni code ici : seulement une empreinte, pour savoir si quelque chose a changé depuis l'envoi.
        Schema::create('envois_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained('ecoles')->cascadeOnDelete();
            $table->string('recipient', 60);
            $table->string('channel', 10);
            $table->string('status', 10);
            $table->string('fingerprint', 64);
            $table->string('provider_id', 191)->nullable();
            $table->string('reason', 191)->nullable();
            $table->timestamp('sent_at');
            $table->unique(['school_id', 'recipient', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envois_codes');
        Schema::table('eleves', fn (Blueprint $table) => $table->dropColumn('parent_email'));
        Schema::table('personnel', fn (Blueprint $table) => $table->dropColumn('email'));
    }
};
