<?php

declare(strict_types=1);

use Automation\RulesController;
use Illuminate\Support\Facades\Route;

// /api/client/servers/{server}/extensions/automation. The panel lets every person of a server through: each action checks its own right.
Route::controller(RulesController::class)->group(function (): void {
    Route::get('/', 'index');
    Route::post('/rules', 'store');
    // No more digits than a number of PHP has.
    Route::where(['rule' => '[0-9]{1,18}', 'run' => '[0-9]{1,18}'])->group(function (): void {
        Route::get('/rules/{rule}', 'show');
        Route::put('/rules/{rule}', 'update');
        Route::delete('/rules/{rule}', 'destroy');
        Route::put('/rules/{rule}/on', 'turn');
        Route::post('/rules/{rule}/run', 'run');
        Route::get('/rules/{rule}/runs', 'runs');
        Route::post('/rules/{rule}/skip', 'skip');
        Route::delete('/rules/{rule}/skip', 'unskip');
        Route::post('/runs/{run}/cancel', 'cancel');
    });
    Route::post('/times', 'times');
    Route::post('/files', 'files');
    Route::post('/trial', 'trial');
    Route::get('/players', 'players');
    Route::get('/export', 'export');
    Route::post('/import', 'import');
    Route::get('/schedules', 'schedules');
});
