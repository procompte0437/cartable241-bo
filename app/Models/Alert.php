<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Alert extends Model
{
    protected $table = 'alertes';

    protected $fillable = ['account_id', 'student_id', 'school_id', 'topic', 'target', 'kind', 'title', 'body', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
