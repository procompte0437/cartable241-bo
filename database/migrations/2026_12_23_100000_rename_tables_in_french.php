<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bases installées avec les premiers noms, en anglais : on renomme sans toucher aux données.
 * Une installation neuve a déjà les noms français : cette migration ne fait alors rien.
 */
return new class extends Migration
{
    private const NAMES = [
        'users' => 'administrateurs', 'password_reset_tokens' => 'reinitialisations_mot_de_passe', 'cache_locks' => 'verrous_cache',
        'jobs' => 'taches', 'job_batches' => 'lots_taches', 'failed_jobs' => 'taches_echouees', 'settings' => 'parametres',
        'accounts' => 'comptes', 'account_tokens' => 'jetons_connexion', 'schools' => 'ecoles', 'school_classes' => 'classes',
        'subjects' => 'matieres', 'staff' => 'personnel', 'courses' => 'enseignements', 'students' => 'eleves',
        'student_photos' => 'photos_eleves', 'student_links' => 'liens_eleves', 'grades' => 'notes', 'remarks' => 'appreciations',
        'notices' => 'messages', 'reports' => 'bulletins',
    ];

    public function up(): void
    {
        foreach (self::NAMES as $old => $new) {
            if (! Schema::hasTable($old) || Schema::hasTable($new)) {
                continue;
            }
            Schema::rename($old, $new);
            if (DB::getDriverName() === 'pgsql') {
                $this->renameKeys($old, $new);
            }
        }
    }

    /** Clés et index suivent le nom de la table, comme dans une installation neuve. */
    private function renameKeys(string $old, string $new): void
    {
        $name = fn (string $key) => $new.substr($key, strlen($old));
        foreach (DB::select('select conname as name from pg_constraint where conrelid = ?::regclass', [$new]) as $key) {
            if (str_starts_with($key->name, $old.'_')) {
                DB::statement("alter table \"$new\" rename constraint \"$key->name\" to \"{$name($key->name)}\"");
            }
        }
        foreach (DB::select('select indexname as name from pg_indexes where schemaname = current_schema() and tablename = ?', [$new]) as $key) {
            if (str_starts_with($key->name, $old.'_')) {
                DB::statement("alter index \"$key->name\" rename to \"{$name($key->name)}\"");
            }
        }
    }
};
