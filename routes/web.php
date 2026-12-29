<?php

use App\Http\Controllers\Gestion\AccessCodeController;
use App\Http\Controllers\Gestion\ClassTemplateController;
use App\Http\Controllers\Gestion\CodeDeliveryController;
use App\Http\Controllers\Gestion\ConsoleController;
use App\Http\Controllers\Gestion\HeadController;
use App\Http\Controllers\Gestion\ReferentielController;
use App\Http\Controllers\Gestion\SchoolDataController;
use App\Http\Controllers\Gestion\StatisticsController;
use App\Http\Controllers\Gestion\StudentImportController;
use App\Http\Controllers\Gestion\StudentRecordController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/gestion');

// Back-office Cartable241 : écoles, abonnements et comptes.
Route::prefix('gestion')->name('gestion.')->group(function () {
    Route::get('/connexion', [ConsoleController::class, 'loginForm'])->name('login');
    Route::post('/connexion', [ConsoleController::class, 'login'])->middleware('throttle:10,1')->name('login.store');

    Route::middleware('auth')->group(function () {
        Route::get('/', [ConsoleController::class, 'home'])->name('home');
        Route::post('/deconnexion', [ConsoleController::class, 'logout'])->name('logout');

        Route::get('/ecoles', [ConsoleController::class, 'schools'])->name('ecoles');
        Route::get('/ecoles/nouvelle', [HeadController::class, 'create'])->name('ecole.nouvelle');
        Route::post('/ecoles', [HeadController::class, 'store'])->name('ecole.creer');
        Route::post('/ecoles/{school}/proviseur', [HeadController::class, 'update'])->name('ecole.proviseur');
        Route::get('/ecoles/{school}', [ConsoleController::class, 'school'])->name('ecole');
        Route::post('/ecoles/{school}/essai', [ConsoleController::class, 'trial'])->name('ecole.essai');
        Route::post('/ecoles/{school}/renouveler', [ConsoleController::class, 'renew'])->name('ecole.renouveler');
        Route::post('/ecoles/{school}/terminer', [ConsoleController::class, 'stop'])->name('ecole.terminer');
        Route::post('/ecoles/{school}/ouverture', [ConsoleController::class, 'openSchool'])->name('ecole.ouverture');
        Route::put('/ecoles/{school}', [ConsoleController::class, 'updateSchool'])->name('ecole.modifier');
        Route::delete('/ecoles/{school}', [ConsoleController::class, 'destroySchool'])->name('ecole.supprimer');
        Route::post('/ecoles/{school}/ville', [ConsoleController::class, 'place'])->name('ecole.ville');
        Route::post('/ecoles/{school}/note', [ConsoleController::class, 'note'])->name('ecole.note');

        Route::prefix('/ecoles/{school}/donnees/{table}')->whereIn('table', array_keys(SchoolDataController::TABLES))->group(function () {
            Route::get('/', [SchoolDataController::class, 'index'])->name('ecole.donnees');
            Route::post('/', [SchoolDataController::class, 'store'])->name('ecole.donnees.ajouter');
            Route::put('/{uid}', [SchoolDataController::class, 'update'])->name('ecole.donnees.modifier');
            Route::delete('/{uid}', [SchoolDataController::class, 'destroy'])->name('ecole.donnees.supprimer');
        });

        Route::put('/ecoles/{school}/personnel/{uid}/acces', [SchoolDataController::class, 'access'])->name('ecole.personnel.acces');
        Route::post('/ecoles/{school}/classes-proposees', [ClassTemplateController::class, 'apply'])->name('ecole.classes-proposees');
        Route::get('/ecoles/{school}/eleves', [StudentImportController::class, 'form'])->name('ecole.eleves');
        Route::get('/ecoles/{school}/eleves/{uid}', [StudentRecordController::class, 'show'])->name('ecole.eleve');
        Route::get('/ecoles/{school}/eleves/{uid}/photo', [StudentRecordController::class, 'photo'])->name('ecole.eleve.photo');
        Route::get('/ecoles/{school}/eleves/{uid}/{type}/{format}', [StudentRecordController::class, 'export'])->whereIn('type', ['bulletins', 'notes', 'absences'])->whereIn('format', ['excel', 'pdf'])->name('ecole.eleve.export');
        Route::post('/ecoles/{school}/eleves', [StudentImportController::class, 'store'])->name('ecole.eleves.store');

        Route::get('/ecoles/{school}/codes', [AccessCodeController::class, 'index'])->name('ecole.codes');
        Route::post('/ecoles/{school}/codes', [AccessCodeController::class, 'store'])->name('ecole.codes.store');
        Route::post('/ecoles/{school}/codes/generer', [AccessCodeController::class, 'generate'])->name('ecole.codes.generer');
        Route::post('/ecoles/{school}/envoi', [CodeDeliveryController::class, 'send'])->name('ecole.envoi');
        Route::post('/ecoles/{school}/envoi/suivi', [CodeDeliveryController::class, 'refresh'])->name('ecole.envoi.suivi');
        Route::post('/ecoles/{school}/envoi/contact', [CodeDeliveryController::class, 'contact'])->name('ecole.envoi.contact');
        Route::post('/ecoles/{school}/codes/{uid}', [AccessCodeController::class, 'renew'])->name('ecole.codes.renouveler');

        Route::get('/comptes', [ConsoleController::class, 'accounts'])->name('comptes');
        Route::get('/comptes/nouveau', [ConsoleController::class, 'newAccount'])->name('compte.nouveau');
        Route::put('/comptes/{account}', [ConsoleController::class, 'updateAccount'])->name('compte.modifier');
        Route::delete('/comptes/{account}', [ConsoleController::class, 'destroyAccount'])->name('compte.supprimer');
        Route::get('/comptes/{account}', [ConsoleController::class, 'account'])->name('compte');
        Route::post('/comptes/{account}/code', [ConsoleController::class, 'resetCode'])->name('compte.code');
        Route::post('/comptes/{account}/appareils', [ConsoleController::class, 'devices'])->name('compte.appareils');
        Route::post('/comptes/{account}/suspendre', [ConsoleController::class, 'blockAccount'])->name('compte.suspendre');

        Route::get('/referentiels', [ReferentielController::class, 'index'])->name('referentiels');
        Route::get('/referentiels/classes', [ClassTemplateController::class, 'index'])->name('referentiels.classes');
        Route::post('/niveaux', [ClassTemplateController::class, 'storeLevel'])->name('niveaux.store');
        Route::put('/niveaux/{level}', [ClassTemplateController::class, 'updateLevel'])->name('niveaux.update');
        Route::delete('/niveaux/{level}', [ClassTemplateController::class, 'destroyLevel'])->name('niveaux.destroy');
        Route::post('/niveaux/{level}/classes', [ClassTemplateController::class, 'store'])->name('niveaux.classes.store');
        Route::put('/classes-proposees/{template}', [ClassTemplateController::class, 'update'])->name('classes-proposees.update');
        Route::delete('/classes-proposees/{template}', [ClassTemplateController::class, 'destroy'])->name('classes-proposees.destroy');
        Route::get('/referentiels/comptes', [ConsoleController::class, 'accounts'])->name('referentiels.comptes');
        Route::get('/referentiels/ecoles', [ConsoleController::class, 'schools'])->name('referentiels.ecoles');
        Route::post('/provinces', [ReferentielController::class, 'storeProvince'])->name('provinces.store');
        Route::put('/provinces/{province}', [ReferentielController::class, 'updateProvince'])->name('provinces.update');
        Route::delete('/provinces/{province}', [ReferentielController::class, 'destroyProvince'])->name('provinces.destroy');
        Route::post('/provinces/{province}/villes', [ReferentielController::class, 'storeCity'])->name('villes.store');
        Route::put('/villes/{city}', [ReferentielController::class, 'updateCity'])->name('villes.update');
        Route::delete('/villes/{city}', [ReferentielController::class, 'destroyCity'])->name('villes.destroy');

        Route::get('/statistiques', [StatisticsController::class, 'index'])->name('statistiques');
        Route::get('/statistiques/{type}/{format}', [StatisticsController::class, 'export'])->whereIn('type', array_keys(StatisticsController::EXPORTS))->whereIn('format', ['excel', 'pdf'])->name('statistiques.export');

        Route::get('/reglages', [ConsoleController::class, 'settings'])->name('reglages');
        Route::post('/reglages', [ConsoleController::class, 'saveSettings'])->name('reglages.store');
        Route::post('/reglages/envoi', [CodeDeliveryController::class, 'settings'])->name('reglages.envoi');
        Route::post('/reglages/envoi/essai', [CodeDeliveryController::class, 'test'])->middleware('throttle:10,1')->name('reglages.essai');
    });
});
