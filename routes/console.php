<?php

use App\Models\User;
use App\Services\DemoSchool;
use Illuminate\Support\Facades\Artisan;

// Crée (ou met à jour) un accès au back-office : php artisan cartable:admin admin@cartable241.com
Artisan::command('cartable:admin {email}', function (string $email) {
    $password = $this->secret('Mot de passe (8 caractères minimum)');
    if (strlen((string) $password) < 8) {
        $this->error('Mot de passe trop court.');

        return 1;
    }
    User::query()->updateOrCreate(['email' => $email], ['name' => 'Gestion', 'password' => $password]);
    $this->info("Compte de gestion prêt : $email");
})->purpose('Créer un accès au back-office de gestion');

// École fictive pour essayer l'application. Codes connus : jamais en production.
Artisan::command('cartable:demo', function (DemoSchool $demo) {
    if (app()->isProduction()) {
        $this->error('Interdit en production : les codes de démonstration sont publics.');

        return 1;
    }
    $this->table(['Profil', 'Nom', 'Code à entrer'], $demo->create());
})->purpose('Créer une école de démonstration (développement)');
