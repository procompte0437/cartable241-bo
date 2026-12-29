<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** Les provinces et villes, puis le répertoire des écoles du Gabon. L'école de démonstration se crée avec « php artisan cartable:demo ». */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([ReferentielSeeder::class, EcolesGabonSeeder::class, ClassesSeeder::class]);
    }
}
