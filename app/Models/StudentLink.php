<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentLink extends Model
{
    protected $table = 'liens_eleves';

    protected $fillable = ['account_id', 'student_id', 'relation', 'auto'];

    protected function casts(): array
    {
        return ['auto' => 'boolean'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
