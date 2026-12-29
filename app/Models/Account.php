<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    protected $table = 'comptes';

    protected $fillable = ['phone', 'name', 'code_hash', 'blocked', 'last_sync_at', 'last_device'];

    protected $hidden = ['code_hash'];

    /**
     * Ce que le code entré sur ce téléphone a ouvert : « s12 » pour le personnel de l'école 12, « f12 » pour
     * ses enfants dans l'école 12. Null : tout le compte. L'école qui a remis un code ne voit ainsi jamais les autres.
     *
     * @var string[]|null
     */
    public ?array $scope = null;

    protected function casts(): array
    {
        return ['blocked' => 'boolean', 'last_sync_at' => 'datetime'];
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(AccountToken::class);
    }

    /** Ses postes dans les écoles, sauf ceux que l'administration a désactivés. */
    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class)->where('deleted', false)->where('disabled', false)->when($this->scope !== null, fn ($q) => $q->whereIn('school_id', $this->opened('s')));
    }

    /** Ses enfants (parent) ou lui-même (élève). */
    public function links(): HasMany
    {
        return $this->hasMany(StudentLink::class)
            ->when($this->scope !== null, fn ($q) => $q->whereIn('student_id', Student::query()->select('id')->whereIn('school_id', $this->opened('f'))));
    }

    /** @return int[] écoles ouvertes par ce téléphone */
    private function opened(string $kind): array
    {
        return array_values(array_map(fn (string $s) => (int) substr($s, 1), array_filter($this->scope ?? [], fn (string $s) => $s[0] === $kind)));
    }
}
