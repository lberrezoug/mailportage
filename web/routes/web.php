<?php

use App\Http\Controllers\Auth\AccessLinkController;
use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\DestinationController;
use App\Http\Controllers\MigrationController;
use App\Http\Controllers\TransferActionController;
use App\Http\Controllers\TransferStatusController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\EnterTenant;
use App\Http\Middleware\RequireTwoFactor;
use Illuminate\Support\Facades\Route;

Route::get('/login', [SignInController::class, 'form'])->name('login');
Route::post('/login', [SignInController::class, 'signIn']);
Route::get('/language/{language}', [SignInController::class, 'language']);
Route::get('/password/forgotten', [AccessLinkController::class, 'forgotten']);
Route::post('/password/forgotten', [AccessLinkController::class, 'sendReset']);
Route::get('/access/{token}', [AccessLinkController::class, 'form'])->where('token', '[A-Za-z0-9]{64}');
Route::post('/access/{token}', [AccessLinkController::class, 'save'])->where('token', '[A-Za-z0-9]{64}');

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [SignInController::class, 'signOut']);
    Route::get('/two-factor', [TwoFactorController::class, 'form']);
    Route::post('/two-factor', [TwoFactorController::class, 'enable'])->middleware('throttle:10,5');
});

Route::middleware(['auth', RequireTwoFactor::class, EnterTenant::class])->group(function (): void {
    Route::redirect('/', '/migrations');
    Route::controller(MigrationController::class)->prefix('migrations')->group(function (): void {
        Route::get('/', 'index');
        Route::get('/new', 'create');
        Route::post('/', 'store')->middleware('throttle:60,60');
        Route::get('/microsoft365.ps1', 'script');
        Route::prefix('{transfer}')->whereUuid('transfer')->group(function (): void {
            Route::get('/', 'show');
            Route::get('/prepare', 'prepare');
            Route::post('/microsoft/{side}', 'microsoft')->whereIn('side', ['source', 'dest']);
            Route::get('/accounts', 'accounts');
            Route::post('/accounts', 'addAccount');
            Route::get('/template.csv', 'template');
            Route::post('/import', 'import')->middleware('throttle:30,10');
            Route::post('/check', 'check');
            Route::get('/results', 'results');
            Route::get('/problems.csv', 'problems');
            Route::post('/launch', 'launch');
            Route::post('/again', 'again');
            Route::post('/stop', 'stop');
            Route::prefix('/accounts/{mailbox}')->whereUuid('mailbox')->group(function (): void {
                Route::get('/', 'account');
                Route::post('/passwords', 'correct');
                Route::post('/restart', 'restartAccount');
                Route::post('/stop', 'stopAccount');
                Route::delete('/', 'removeAccount');
            });
        });
    });
    Route::controller(DestinationController::class)->prefix('migrations/{transfer}/destination')->whereUuid('transfer')->group(function (): void {
        Route::post('/', 'access')->middleware('throttle:20,10');
        Route::delete('/', 'forget');
        Route::post('/create', 'create')->middleware('throttle:20,10');
        Route::post('/passwords.csv', 'passwords')->middleware('throttle:20,10');
    });
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'invite'])->middleware('throttle:30,60');
    Route::post('/users/{user}/invitation', [UserController::class, 'resend'])->whereUuid('user')->middleware('throttle:30,60');
    Route::post('/users/{user}/two-factor', [UserController::class, 'resetTwoFactor'])->whereUuid('user');
    Route::delete('/users/{user}', [UserController::class, 'remove'])->whereUuid('user');

    Route::get('/transfers/{transfer}/status', [TransferStatusController::class, 'show'])->whereUuid('transfer');
    Route::get('/runs/{run}/log', [TransferStatusController::class, 'log'])->whereUuid('run');
    Route::post('/transfers/{transfer}/check', [TransferActionController::class, 'check'])->whereUuid('transfer');
    Route::post('/transfers/{transfer}/launch', [TransferActionController::class, 'launch'])->whereUuid('transfer');
    Route::post('/transfers/{transfer}/sync', [TransferActionController::class, 'sync'])->whereUuid('transfer');
    Route::post('/transfers/{transfer}/stop', [TransferActionController::class, 'stop'])->whereUuid('transfer');
});
