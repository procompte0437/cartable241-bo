<?php

use Database\Seeders\ClassesSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Les sections A à D de 2nde et de 1ère, jusque-là seulement proposées, sont créées d'office à la place de « 2nde S », « 1ère B »… */
return new class extends Migration
{
    public function up(): void
    {
        $levels = DB::table('niveaux')->whereIn('name', ClassesSeeder::WITH_SECTIONS)->pluck('name', 'id');
        foreach ($levels as $id => $name) {
            DB::table('classes_proposees')->where('level_id', $id)->whereIn('name', ["$name A", "$name B", "$name C", "$name D"])->update(['automatic' => true]);
            DB::table('classes_proposees')->where('level_id', $id)->where('name', $name)->update(['automatic' => false]);
        }
        app()->call([app(ClassesSeeder::class), 'run']);
    }

    public function down(): void
    {
        // Les classes ajoutées aux écoles ont pu recevoir des élèves : on ne les retire pas.
    }
};
