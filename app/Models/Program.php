<?php

namespace App\Models;

/** Programme annuel d'une matière dans une classe : ses chapitres, par période. */
class Program extends SchoolRecord
{
    protected $table = 'programmes';

    protected function fieldCasts(): array
    {
        return ['chapters' => 'array'];
    }
}
