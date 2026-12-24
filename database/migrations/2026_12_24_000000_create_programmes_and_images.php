<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Programme annuel de chaque matière, et photos jointes aux devoirs et messages. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('programmes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained('ecoles')->cascadeOnDelete();
            $table->string('uid', 100); // enseignement.année
            $table->string('course_uid', 40);
            $table->string('year', 9);
            $table->json('chapters'); // [{title, term, done}]
            $table->boolean('deleted')->default(false);
            $table->unsignedBigInteger('client_updated_at')->default(0);
            $table->unsignedBigInteger('rev')->default(0);
            $table->timestamps();
            $table->unique(['school_id', 'uid']);
            $table->index(['school_id', 'rev']);
        });

        Schema::table('messages', fn (Blueprint $table) => $table->json('images')->nullable()); // empreintes des photos jointes

        // À part : les photos ne doivent pas être relues à chaque synchronisation.
        Schema::create('images_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained('ecoles')->cascadeOnDelete();
            $table->string('hash', 40);
            $table->longText('data');
            $table->timestamps();
            $table->unique(['school_id', 'hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('images_messages');
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('images'));
        Schema::dropIfExists('programmes');
    }
};
