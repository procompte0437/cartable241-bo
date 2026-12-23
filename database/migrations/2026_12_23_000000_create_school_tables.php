<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Écoles, comptes et vie scolaire.
 *
 * Un compte = un numéro de téléphone + un code. Ce qu'il peut voir ne dépend pas
 * du compte lui-même mais de ses rattachements :
 *  - staff.account_id : membre d'une école (direction ou enseignant), une ou plusieurs écoles ;
 *  - student_links    : parent d'un ou plusieurs élèves, ou élève lui-même.
 *
 * Comme dans Ardoise241, chaque ligne synchronisée garde l'identifiant créé sur le
 * téléphone (uid) et une révision (rev), ici propre à l'école.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parametres', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });

        Schema::create('comptes', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique();
            $table->string('name', 60);
            $table->string('code_hash');
            $table->boolean('blocked')->default(false);
            $table->timestamp('last_sync_at')->nullable();
            $table->string('last_device', 120)->nullable();
            $table->timestamps();
        });

        Schema::create('jetons_connexion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('comptes')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('device', 120)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ecoles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->nullable()->constrained('comptes')->nullOnDelete();
            $table->string('name', 80);
            $table->string('city', 60)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('head', 60)->nullable();       // chef d'établissement, signe les bulletins
            $table->string('year', 9);                    // 2026-2027
            $table->unsignedTinyInteger('terms')->default(3); // 3 trimestres ou 2 semestres
            $table->timestamp('trial_started_at');
            $table->unsignedInteger('trial_days')->nullable(); // null = durée globale
            $table->timestamp('paid_until')->nullable();
            $table->boolean('blocked')->default(false);
            $table->unsignedBigInteger('rev')->default(0);
            $table->timestamp('last_sync_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });

        $this->records('classes', function (Blueprint $table) {
            $table->string('name', 40);
            $table->string('level', 40)->nullable();
            $table->unsignedInteger('position')->default(0);
        });

        $this->records('matieres', function (Blueprint $table) {
            $table->string('name', 60);
            $table->unsignedInteger('position')->default(0);
        });

        $this->records('personnel', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->constrained('comptes')->nullOnDelete();
            $table->string('name', 60);
            $table->string('phone', 30)->nullable();
            $table->string('role', 10)->default('teacher'); // direction | teacher
            $table->string('invite_code', 12)->nullable()->unique(); // effacé dès qu'il a servi
            $table->index('account_id');
        });

        $this->records('enseignements', function (Blueprint $table) {
            $table->string('class_uid', 40);
            $table->string('subject_uid', 40);
            $table->string('staff_uid', 40)->nullable();
            $table->decimal('coef', 4, 1)->default(1);
        });

        $this->records('eleves', function (Blueprint $table) {
            $table->string('class_uid', 40)->nullable();
            $table->string('matricule', 30)->nullable();
            $table->string('last_name', 60);
            $table->string('first_name', 60)->nullable();
            $table->string('sex', 1)->nullable();
            $table->string('birth_date', 10)->nullable();
            $table->string('birth_place', 60)->nullable();
            $table->string('parent_code', 12)->nullable()->unique();
            $table->string('student_code', 12)->nullable()->unique();
            $table->unsignedTinyInteger('parents')->default(0);      // comptes parents rattachés
            $table->boolean('has_account')->default(false);          // l'élève a son propre compte
            $table->string('photo_hash', 40)->nullable();
            $table->index(['school_id', 'class_uid']);
        });

        // À part : les photos ne doivent pas être relues à chaque synchronisation.
        Schema::create('photos_eleves', function (Blueprint $table) {
            $table->foreignId('student_id')->primary()->constrained('eleves')->cascadeOnDelete();
            $table->longText('data');
        });

        Schema::create('liens_eleves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('comptes')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('eleves')->cascadeOnDelete();
            $table->string('relation', 10); // parent | student
            $table->timestamps();
            $table->unique(['account_id', 'student_id']);
        });

        $this->records('evaluations', function (Blueprint $table) {
            $table->string('course_uid', 40);
            $table->unsignedTinyInteger('term');
            $table->string('title', 60);
            $table->string('held_on', 10);
            $table->decimal('max', 5, 1)->default(20);
            $table->decimal('weight', 4, 1)->default(1);
            $table->index(['school_id', 'course_uid']);
        });

        $this->records('notes', function (Blueprint $table) {
            $table->string('eval_uid', 40);
            $table->string('student_uid', 40);
            $table->decimal('value', 5, 2)->nullable();
            $table->boolean('absent')->default(false);
            $table->index(['school_id', 'eval_uid']);
            $table->index(['school_id', 'student_uid']);
        });

        $this->records('absences', function (Blueprint $table) {
            $table->string('student_uid', 40);
            $table->string('class_uid', 40);
            $table->string('day', 10);
            $table->string('slot', 2);  // M, A (matin, après-midi) ou l'heure : 07, 08…
            $table->string('kind', 10); // absence | retard
            $table->boolean('justified')->default(false);
            $table->string('reason', 200)->nullable();        // noté par la direction
            $table->string('parent_reason', 200)->nullable(); // envoyé par la famille
            $table->index(['school_id', 'student_uid']);
        });

        $this->records('appreciations', function (Blueprint $table) {
            $table->string('student_uid', 40);
            $table->string('course_uid', 40)->nullable(); // null = avis du conseil de classe
            $table->unsignedTinyInteger('term');
            $table->string('text', 200);
        });

        $this->records('messages', function (Blueprint $table) {
            $table->string('kind', 10)->default('info');       // info | devoir
            $table->string('audience', 10)->default('all');    // all | families | staff | class
            $table->string('class_uid', 40)->nullable();
            $table->string('title', 80);
            $table->text('body')->nullable();
            $table->string('due_on', 10)->nullable();
            $table->string('author_uid', 40)->nullable();
            $table->string('author_name', 60)->nullable();
            $table->unsignedBigInteger('sent_at');
        });

        // Bulletins publiés : figés, une correction de note ne les change pas en silence.
        $this->records('bulletins', function (Blueprint $table) {
            $table->string('student_uid', 40);
            $table->string('class_uid', 40);
            $table->unsignedTinyInteger('term');
            $table->json('data');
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
        foreach (['bulletins', 'messages', 'appreciations', 'absences', 'notes', 'evaluations', 'liens_eleves', 'photos_eleves', 'eleves', 'enseignements', 'personnel', 'matieres', 'classes', 'ecoles', 'jetons_connexion', 'comptes', 'parametres'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
