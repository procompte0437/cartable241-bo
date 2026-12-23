<?php

use App\Http\Controllers\Gestion\ConsoleController;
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
        Route::get('/ecoles/{school}', [ConsoleController::class, 'school'])->name('ecole');
        Route::post('/ecoles/{school}/essai', [ConsoleController::class, 'trial'])->name('ecole.essai');
        Route::post('/ecoles/{school}/renouveler', [ConsoleController::class, 'renew'])->name('ecole.renouveler');
        Route::post('/ecoles/{school}/terminer', [ConsoleController::class, 'stop'])->name('ecole.terminer');
        Route::post('/ecoles/{school}/suspendre', [ConsoleController::class, 'blockSchool'])->name('ecole.suspendre');
        Route::post('/ecoles/{school}/note', [ConsoleController::class, 'note'])->name('ecole.note');

        Route::get('/comptes', [ConsoleController::class, 'accounts'])->name('comptes');
        Route::get('/comptes/{account}', [ConsoleController::class, 'account'])->name('compte');
        Route::post('/comptes/{account}/code', [ConsoleController::class, 'resetCode'])->name('compte.code');
        Route::post('/comptes/{account}/appareils', [ConsoleController::class, 'devices'])->name('compte.appareils');
        Route::post('/comptes/{account}/suspendre', [ConsoleController::class, 'blockAccount'])->name('compte.suspendre');

        Route::get('/reglages', [ConsoleController::class, 'settings'])->name('reglages');
        Route::post('/reglages', [ConsoleController::class, 'saveSettings'])->name('reglages.store');
    });
});
