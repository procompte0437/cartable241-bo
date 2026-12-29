<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Dernier envoi des codes d'une personne, par SMS ou par e-mail. */
class CodeDelivery extends Model
{
    protected $table = 'envois_codes';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
