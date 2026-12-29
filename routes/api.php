<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\FamilyController;
use App\Http\Controllers\Api\PlaceController;
use App\Http\Controllers\Api\SchoolController;
use App\Http\Controllers\Api\SignupController;
use Illuminate\Support\Facades\Route;

// Application mobile : comptes par téléphone + code, données synchronisées.
// Chaque limite a son nom : sans lui, Laravel les compte toutes ensemble pour une même connexion.
Route::prefix('app')->group(function () {
    Route::middleware('throttle:15,1,connexion')->group(function () {
        Route::post('/register', [AccountController::class, 'register']);
        Route::post('/login', [AccountController::class, 'login']);
    });
    Route::post('/invite', [AccountController::class, 'checkInvite'])->middleware('throttle:40,1,verification');

    // Un code a 8 caractères au hasard ; toute une classe peut entrer par la même connexion.
    Route::post('/enter', [AccountController::class, 'enter'])->middleware('throttle:40,1,code');

    Route::get('/places', PlaceController::class)->middleware('throttle:60,1,listes');
    Route::get('/places/schools', [PlaceController::class, 'schools'])->middleware('throttle:60,1,listes');

    // Un élève s'inscrit avec sa photo. Toute une classe peut passer par la même connexion.
    Route::prefix('places/schools/{school}')->whereNumber('school')->group(function () {
        Route::get('/classes', [SignupController::class, 'classes'])->middleware('throttle:60,1,classes');
        Route::post('/students', [SignupController::class, 'store'])->middleware('throttle:40,1,inscription');
    });

    Route::middleware('app.account')->group(function () {
        Route::get('/me', [AccountController::class, 'me']);
        Route::post('/profile', [AccountController::class, 'profile']);
        Route::post('/logout', [AccountController::class, 'logout']);
        Route::middleware('throttle:10,1,compte')->group(function () {
            Route::post('/join', [AccountController::class, 'join']);
            Route::post('/code', [AccountController::class, 'changeCode']);
            Route::post('/account/delete', [AccountController::class, 'destroy']);
        });

        // Relevé en arrière-plan par le téléphone des parents.
        Route::get('/alerts', [FamilyController::class, 'alerts']);
        Route::get('/notifications', [FamilyController::class, 'notifications']);

        // Parents et élèves.
        Route::prefix('family')->group(function () {
            Route::get('/', [FamilyController::class, 'show']);
            Route::get('/{student}/photo', [FamilyController::class, 'photo'])->whereNumber('student');
            Route::post('/{student}/photo', [FamilyController::class, 'uploadPhoto'])->whereNumber('student')->middleware('throttle:20,1,photo');
            Route::get('/{student}/images/{hash}', [FamilyController::class, 'image'])->whereNumber('student')->where('hash', '[0-9a-f]{40}');
            Route::post('/{student}/absences/{absence}', [FamilyController::class, 'reason'])->whereNumber(['student', 'absence']);
            Route::delete('/{student}', [FamilyController::class, 'unlink'])->whereNumber('student');
        });

        // Personnel de l'école.
        Route::prefix('schools/{school}')->whereNumber('school')->group(function () {
            Route::middleware('school.staff')->group(function () {
                Route::post('/sync', [SchoolController::class, 'sync']);
                Route::get('/students/{uid}/photo', [SchoolController::class, 'photo']);
                Route::post('/classes/{uid}/check', [SchoolController::class, 'checkGradesCode'])->middleware('throttle:10,1,code-notes');
                Route::get('/images/{hash}', [SchoolController::class, 'image'])->where('hash', '[0-9a-f]{40}');
                Route::post('/images/{hash}', [SchoolController::class, 'uploadImage'])->where('hash', '[0-9a-f]{40}');
            });
            Route::middleware('school.staff:direction')->group(function () {
                Route::post('/', [SchoolController::class, 'update']);
                Route::post('/year', [SchoolController::class, 'nextYear']);
                Route::post('/reports', [SchoolController::class, 'reports']);
                Route::post('/students/{uid}/photo', [SchoolController::class, 'uploadPhoto']);
                Route::post('/{type}/{uid}/codes', [SchoolController::class, 'renewCodes'])->whereIn('type', ['students', 'staff', 'classes']);
            });
        });
    });
});
