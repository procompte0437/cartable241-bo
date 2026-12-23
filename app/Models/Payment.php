<?php

namespace App\Models;

class Payment extends SchoolRecord
{
    public const METHODS = ['especes', 'mobile', 'virement', 'cheque', 'remise'];

    protected $table = 'paiements';

    protected function fieldCasts(): array
    {
        return ['amount' => 'integer', 'cancelled' => 'boolean'];
    }
}
