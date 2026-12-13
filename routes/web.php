<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DecideController;
use App\Http\Controllers\FraudFlagController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HoldController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\RulesetController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SimulatorController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
Route::get('/health', HealthController::class)->name('health');
Route::post('/decide', DecideController::class);

Route::get('/sessions', [SessionController::class, 'index'])->name('sessions.index');
Route::get('/sessions/{session}', [SessionController::class, 'show'])->name('sessions.show');

Route::get('/rulesets', [RulesetController::class, 'index'])->name('rulesets.index');
Route::get('/holds', [HoldController::class, 'index'])->name('holds.index');
Route::get('/fraud', [FraudFlagController::class, 'index'])->name('fraud.index');
Route::get('/ledger', [LedgerController::class, 'index'])->name('ledger.index');

Route::get('/simulator', [SimulatorController::class, 'index'])->name('simulator.index');
Route::post('/simulator/event', [SimulatorController::class, 'runEvent'])->name('simulator.event');
Route::post('/simulator/night0', [SimulatorController::class, 'runNight0'])->name('simulator.night0');
