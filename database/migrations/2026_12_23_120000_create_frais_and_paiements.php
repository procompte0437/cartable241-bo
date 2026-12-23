<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Frais de scolarité et paiements, synchronisés comme le reste. Montants en francs CFA, sans centimes. */
return new class extends Migration
{
    public function up(): void
    {
        $this->records('frais', function (Blueprint $table) {
            $table->string('name', 60);                    // Inscription, 1re tranche…
            $table->string('class_uid', 40)->nullable();   // null = toutes les classes
            $table->string('year', 9);
            $table->unsignedInteger('amount');
            $table->string('due_on', 10)->nullable();
        });

        // Un paiement ne se modifie pas et ne se supprime pas : il s'annule, avec un motif.
        $this->records('paiements', function (Blueprint $table) {
            $table->string('student_uid', 40);
            $table->string('year', 9);
            $table->unsignedInteger('amount');
            $table->string('paid_on', 10);
            $table->string('method', 10);                  // especes | mobile | virement | cheque | remise
            $table->string('number', 20);                  // numéro du reçu, créé sur l'appareil
            $table->string('reference', 60)->nullable();
            $table->string('author_uid', 40)->nullable();
            $table->string('author_name', 60)->nullable();
            $table->boolean('cancelled')->default(false);
            $table->string('cancel_reason', 200)->nullable();
            $table->string('cancelled_by', 60)->nullable();
            $table->index(['school_id', 'student_uid']);
        });
    }

    private function records(string $name, Closure $columns): void
    {
        Schema::create($name, function (Blueprint $table) use ($columns) {
            $table->id();
            $table->foreignId('school_id')->constrained('ecoles')->cascadeOnDelete();
            $table->string('uid', 100);
            $columns($table);
            $table->boolean('deleted')->default(false);
            $table->unsignedBigInteger('client_updated_at')->default(0);
            $table->unsignedBigInteger('rev')->default(0);
            $table->timestamps();
            $table->unique(['school_id', 'uid']);
            $table->index(['school_id', 'rev']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paiements');
        Schema::dropIfExists('frais');
    }
};
