<?php

namespace Database\Seeders;

use App\Models\City;
use App\Models\Province;
use App\Models\School;
use Illuminate\Database\Seeder;

/**
 * Les 9 provinces du Gabon, leurs communes et chefs-lieux de département.
 * Rejouable : n'ajoute que ce qui manque, puis rattache les écoles qui n'ont pas encore de ville.
 */
class ReferentielSeeder extends Seeder
{
    private const PLACES = [
        'Estuaire' => ['Libreville', 'Akanda', 'Owendo', 'Ntoum', 'Kango', 'Cocobeach', 'Ndzomoé'],
        'Haut-Ogooué' => ['Franceville', 'Moanda', 'Mounana', 'Okondja', 'Akiéni', 'Bakoumba', 'Bongoville', 'Lékoni', 'Boumango', 'Aboumi', 'Ngouoni', 'Onga'],
        'Moyen-Ogooué' => ['Lambaréné', 'Ndjolé'],
        'Ngounié' => ['Mouila', 'Ndendé', 'Lébamba', 'Mbigou', 'Mimongo', 'Malinga', 'Fougamou', 'Mandji', 'Guiétsou'],
        'Nyanga' => ['Tchibanga', 'Mayumba', 'Mabanda', 'Moabi', 'Ndindi', 'Moulengui-Binza', 'Doussala'],
        'Ogooué-Ivindo' => ['Makokou', 'Booué', 'Mékambo', 'Ovan', 'Lopé'],
        'Ogooué-Lolo' => ['Koulamoutou', 'Lastoursville', 'Pana', 'Iboundji'],
        'Ogooué-Maritime' => ['Port-Gentil', 'Gamba', 'Omboué'],
        'Woleu-Ntem' => ['Oyem', 'Bitam', 'Minvoul', 'Mitzic', 'Médouneu'],
    ];

    public function run(): void
    {
        foreach (self::PLACES as $name => $cities) {
            $province = Province::query()->firstOrCreate(['name' => $name]);
            foreach ($cities as $city) {
                $province->cities()->firstOrCreate(['name' => $city]);
            }
        }

        $linked = 0;
        foreach (School::query()->whereNull('city_id')->whereNotNull('city')->distinct()->pluck('city') as $city) {
            $fields = City::fields(['city' => $city]);
            if ($fields['city_id']) {
                $linked += School::query()->whereNull('city_id')->where('city', $city)->update($fields);
            }
        }
        $this->command?->info(Province::query()->count().' provinces, '.City::query()->count()." villes, $linked école(s) rattachée(s).");
    }
}
