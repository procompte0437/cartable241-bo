<?php

namespace Database\Seeders;

use App\Models\School;
use App\Services\AccountService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Répertoire des établissements du Gabon (database/data/ecoles_gabon.csv).
 * Rejouable : une école déjà présente n'est ni modifiée ni ajoutée une seconde fois.
 * Source : © les contributeurs d'OpenStreetMap (licence ODbL), complété par la presse gabonaise.
 */
class EcolesGabonSeeder extends Seeder
{
    public function run(): void
    {
        $file = fopen(database_path('data/ecoles_gabon.csv'), 'r') ?: throw new RuntimeException('ecoles_gabon.csv introuvable.');
        $known = School::query()->get(['name', 'city'])->mapWithKeys(fn (School $s) => [School::directoryKey($s->name, $s->city) => true])->all();
        $now = now();
        $rows = [];
        fgetcsv($file, escape: ''); // titres des colonnes
        while ($line = fgetcsv($file, escape: '')) {
            [$name, $city, $province, $phone, $source] = $line;
            $key = School::directoryKey($name, $city);
            if (isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $rows[] = [
                'name' => $name, 'city' => $city, 'phone' => $phone ?: null,
                'note' => "Province : $province. Source : $source.",
                'year' => AccountService::currentYear(), 'trial_started_at' => $now, 'rev' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        fclose($file);
        DB::transaction(fn () => collect($rows)->chunk(100)->each(fn ($chunk) => School::query()->insert($chunk->values()->all())));
        $this->command?->info(count($rows).' école(s) ajoutée(s) au répertoire.');
    }
}
