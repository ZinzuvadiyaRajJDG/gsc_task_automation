<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AnalysisController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientDataController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GscConnectionController;
use App\Http\Controllers\GscPerformanceController;
use App\Http\Controllers\OpportunityController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RulesController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware(['auth', 'active', 'throttle:240,1'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::redirect('/', '/dashboard');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // Clients
    Route::get('/clients', [ClientController::class, 'index'])->name('clients.index');
    Route::get('/clients/create', [ClientController::class, 'create'])->name('clients.create');
    Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
    Route::get('/clients/{client}', [ClientController::class, 'show'])->name('clients.show');
    Route::get('/clients/{client}/edit', [ClientController::class, 'edit'])->name('clients.edit');
    Route::put('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');
    Route::patch('/clients/{client}/status', [ClientController::class, 'toggleStatus'])->name('clients.status');
    Route::patch('/clients/{client}/automation', [ClientController::class, 'toggleAutomation'])->name('clients.automation');

    // Google Search Console connection (per client)
    Route::get('/clients/{client}/gsc/properties', [GscConnectionController::class, 'properties'])->name('gsc.properties');
    Route::post('/clients/{client}/gsc/property', [GscConnectionController::class, 'selectProperty'])->name('gsc.select');
    Route::post('/clients/{client}/gsc/test', [GscConnectionController::class, 'test'])->middleware('throttle:12,1')->name('gsc.test');
    Route::delete('/clients/{client}/gsc', [GscConnectionController::class, 'disconnect'])->name('gsc.disconnect');
    Route::get('/clients/{client}/gsc/oauth', [GscConnectionController::class, 'oauthRedirect'])->name('gsc.oauth.redirect');
    Route::get('/gsc/oauth/callback', [GscConnectionController::class, 'oauthCallback'])->name('gsc.oauth.callback');

    // GSC performance
    Route::get('/gsc', [GscPerformanceController::class, 'index'])->name('gsc.performance');
    Route::post('/gsc/fetch', [GscPerformanceController::class, 'fetch'])->middleware('throttle:12,1')->name('gsc.fetch');
    Route::get('/gsc/export', [GscPerformanceController::class, 'export'])->name('gsc.export');

    // SEO opportunities (deterministic findings)
    Route::get('/opportunities', [OpportunityController::class, 'index'])->name('opportunities.index');
    Route::get('/opportunities/{opportunity}', [OpportunityController::class, 'show'])->name('opportunities.show');
    Route::post('/opportunities/{opportunity}/generate', [OpportunityController::class, 'generate'])->middleware('throttle:12,1')->name('opportunities.generate');

    // Analysis (Run Now + history)
    Route::get('/analysis', [AnalysisController::class, 'index'])->name('analysis.index');
    Route::get('/analysis/create', [AnalysisController::class, 'create'])->name('analysis.create');
    Route::post('/analysis', [AnalysisController::class, 'store'])->middleware('throttle:12,1')->name('analysis.store');
    Route::get('/analysis/{run}', [AnalysisController::class, 'show'])->name('analysis.show');
    Route::post('/analysis/{run}/advance', [AnalysisController::class, 'advance'])->name('analysis.advance');
    Route::post('/analysis/{run}/retry', [AnalysisController::class, 'retry'])->name('analysis.retry');

    // Tasks (human review + execution)
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
    Route::put('/tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
    Route::post('/tasks/{task}/transition', [TaskController::class, 'transition'])->name('tasks.transition');
    Route::patch('/tasks/{task}/assign', [TaskController::class, 'assign'])->name('tasks.assign');
    Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy');

    // Reports & pilot time tracking
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    Route::put('/reports/time/{timeTracking}', [ReportController::class, 'saveTime'])->name('reports.time');

    // Settings & user management: administrators only (enforced server-side).
    Route::middleware('admin')->group(function () {
        Route::get('/settings/general', [SettingsController::class, 'general'])->name('settings.general');
        Route::get('/settings/gsc', [SettingsController::class, 'gsc'])->name('settings.gsc');
        Route::get('/settings/gemini', [SettingsController::class, 'gemini'])->name('settings.gemini');
        Route::get('/settings/seo-rules', [RulesController::class, 'show'])->name('settings.rules');
        Route::put('/settings/seo-rules', [RulesController::class, 'update'])->name('settings.rules.update');
        Route::delete('/settings/seo-rules', [RulesController::class, 'restore'])->name('settings.rules.restore');
        Route::put('/settings/general', [SettingsController::class, 'updateGeneral'])->name('settings.general.update');
        Route::put('/settings/gsc/service-account', [SettingsController::class, 'saveServiceAccount'])->name('settings.gsc.service-account');
        Route::delete('/settings/gsc/service-account', [SettingsController::class, 'removeServiceAccount'])->name('settings.gsc.service-account.remove');
        Route::put('/settings/gsc/oauth', [SettingsController::class, 'saveOauth'])->name('settings.gsc.oauth');
        Route::delete('/settings/gsc/oauth', [SettingsController::class, 'removeOauth'])->name('settings.gsc.oauth.remove');
        Route::put('/settings/gemini', [SettingsController::class, 'updateGemini'])->name('settings.gemini.update');
        Route::post('/settings/gemini/test', [SettingsController::class, 'testGemini'])->middleware('throttle:12,1')->name('settings.gemini.test');

        Route::get('/settings/automation', [AutomationController::class, 'show'])->name('settings.automation');
        Route::put('/settings/automation', [AutomationController::class, 'update'])->name('settings.automation.update');
        Route::post('/settings/automation/run-now', [AutomationController::class, 'runNow'])->middleware('throttle:12,1')->name('settings.automation.run-now');
        Route::post('/settings/automation/test', [AutomationController::class, 'testScheduler'])->middleware('throttle:12,1')->name('settings.automation.test');
        Route::post('/settings/automation/cycles/{cycle}/retry', [AutomationController::class, 'retry'])->name('settings.automation.retry');

        Route::get('/settings/client-data', [ClientDataController::class, 'show'])->name('settings.client-data');
        Route::delete('/settings/client-data', [ClientDataController::class, 'destroy'])->name('settings.client-data.destroy');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::patch('/users/{user}/active', [UserController::class, 'toggleActive'])->name('users.active');
    });

    // Activity log (admins see everything, members their own and their clients' events)
    Route::get('/activity-logs', [ActivityLogController::class, 'index'])->name('logs.index');
});
