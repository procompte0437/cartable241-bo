<?php

namespace App\Models;

/** Un cours de l'emploi du temps, répété chaque semaine. */
class Lesson extends SchoolRecord
{
    protected $table = 'emploi_du_temps';

    protected function fieldCasts(): array
    {
        return ['weekday' => 'integer'];
    }
}
