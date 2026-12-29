<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Classes proposées aux écoles, gérées dans Référentiels. La liste de départ est écrite ici, une seule fois :
 * ce que l'admin supprime ensuite ne revient pas.
 */
return new class extends Migration
{
    private const LEVELS = [
        'college' => ['6e', '5e', '4e', '3e'],
        'lycee' => ['2nde S', '2nde LE', '1ère S', '1ère B', '1ère A1', '1ère A2', 'Tle A1', 'Tle A2', 'Tle B', 'Tle C', 'Tle D'],
    ];

    public function up(): void
    {
        Schema::create('niveaux', function (Blueprint $table) {
            $table->id();
            $table->string('name', 30);
            $table->string('cycle', 10); // college | lycee
            $table->unsignedSmallInteger('position');
            $table->timestamps();
        });
        Schema::create('classes_proposees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('level_id')->constrained('niveaux')->cascadeOnDelete();
            $table->string('name', 40);
            $table->boolean('automatic')->default(false); // créée à l'ouverture de l'école
            $table->timestamps();
        });
        Schema::table('ecoles', function (Blueprint $table) {
            $table->string('type', 10)->nullable(); // college | lycee | autre ; vide : d'après son nom
        });

        $now = now();
        $position = 0;
        foreach (self::LEVELS as $cycle => $names) {
            foreach ($names as $name) {
                $level = DB::table('niveaux')->insertGetId(['name' => $name, 'cycle' => $cycle, 'position' => ++$position, 'created_at' => $now, 'updated_at' => $now]);
                $row = fn (string $class, bool $automatic): array => ['level_id' => $level, 'name' => $class, 'automatic' => $automatic, 'created_at' => $now, 'updated_at' => $now];
                $rows = $cycle === 'lycee' ? [$row($name, true)] : []; // une série est déjà une classe
                foreach (['A', 'B', 'C', 'D'] as $letter) {
                    $rows[] = $row("$name $letter", $cycle === 'college');
                }
                DB::table('classes_proposees')->insert($rows);
            }
        }
    }

    public function down(): void
    {
        Schema::table('ecoles', fn (Blueprint $table) => $table->dropColumn('type'));
        Schema::dropIfExists('classes_proposees');
        Schema::dropIfExists('niveaux');
    }
};
