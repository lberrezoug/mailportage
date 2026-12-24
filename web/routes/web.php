<?php

use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SupervisionController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\Auth\AccessLinkController;
use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\DestinationController;
use App\Http\Controllers\MigrationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TransferActionController;
use App\Http\Controllers\TransferStatusController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\EnterOperator;
use App\Http\Middleware\EnterTenant;
use App\Http\Middleware\RequireTwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Each limit has its own name: without it, they would all share one counter.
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
    Route::post('/two-factor', [TwoFactorController::class, 'enable'])->middleware('throttle:10,5,r1');
});

Route::middleware(['auth', RequireTwoFactor::class])->get('/', fn (Request $request) => redirect($request->user()->isOperator() ? '/admin' : '/migrations'));

Route::middleware(['auth', RequireTwoFactor::class])->controller(AlertController::class)->group(function (): void {
    Route::get('/alerts', 'show');
    Route::post('/alerts', 'save');
});
// A link only changes the current visit; this one is remembered for the account.
Route::middleware(['auth', RequireTwoFactor::class])->post('/language/{language}', [SignInController::class, 'language']);

Route::middleware(['auth', RequireTwoFactor::class, EnterOperator::class])->prefix('admin')->group(function (): void {
    Route::controller(SupervisionController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::post('/pause', 'pause');
        Route::post('/emergency-stop', 'emergency');
        Route::post('/release', 'release');
        Route::get('/journal', 'journal');
        Route::prefix('/migrations/{transfer}')->whereUuid('transfer')->group(function (): void {
            Route::get('/', 'migration');
            Route::post('/approve', 'approve');
            Route::post('/refuse', 'refuse');
            Route::post('/stop', 'stop');
        });
    });
    Route::controller(CustomerController::class)->prefix('customers')->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware('throttle:60,60,a1');
        Route::prefix('/{customer}')->whereUuid('customer')->group(function (): void {
            Route::get('/', 'show');
            Route::post('/', 'update');
            Route::post('/status', 'status');
            Route::post('/domains', 'addDomain');
            Route::delete('/domains', 'removeDomain');
            Route::post('/certificates', 'allowCertificate');
            Route::delete('/certificates', 'refuseCertificate');
            Route::post('/users', 'invite')->middleware('throttle:60,60,a2');
            Route::post('/users/{user}/invitation', 'inviteAgain')->whereUuid('user')->middleware('throttle:60,60,a3');
            Route::post('/users/{user}/two-factor', 'resetTwoFactor')->whereUuid('user')->middleware('throttle:60,60,a4');
        });
    });
    Route::get('/settings', [SettingsController::class, 'show']);
    Route::post('/settings', [SettingsController::class, 'save']);
    Route::post('/settings/test-email', [SettingsController::class, 'testEmail'])->middleware('throttle:10,10,a5');
});

Route::middleware(['auth', RequireTwoFactor::class, EnterTenant::class])->group(function (): void {
    Route::controller(MigrationController::class)->prefix('migrations')->group(function (): void {
        Route::get('/', 'index');
        Route::get('/new', 'create');
        Route::post('/', 'store')->middleware('throttle:60,60,r2');
        Route::get('/microsoft365.ps1', 'script');
        Route::prefix('{transfer}')->whereUuid('transfer')->group(function (): void {
            Route::get('/', 'show');
            Route::get('/prepare', 'prepare');
            Route::post('/microsoft/{side}', 'microsoft')->whereIn('side', ['source', 'dest']);
            Route::get('/accounts', 'accounts');
            Route::post('/accounts', 'addAccount');
            Route::get('/template.csv', 'template');
            Route::post('/import', 'import')->middleware('throttle:30,10,r3');
            Route::post('/check', 'check');
            Route::get('/results', 'results');
            Route::get('/problems.csv', 'problems');
            Route::post('/launch', 'launch');
            Route::get('/report', [ReportController::class, 'show'])->middleware('throttle:120,10,rp');
            Route::get('/report.pdf', [ReportController::class, 'pdf'])->middleware('throttle:30,10,r10');
            Route::get('/report.csv', [ReportController::class, 'folders'])->middleware('throttle:30,10,r10');
            Route::get('/not-copied.csv', [ReportController::class, 'missing'])->middleware('throttle:30,10,r10');
            Route::post('/finish', [ReportController::class, 'finish']);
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
        Route::post('/', 'access')->middleware('throttle:20,10,r4');
        Route::delete('/', 'forget');
        Route::post('/create', 'create')->middleware('throttle:20,10,r5');
        Route::post('/passwords.csv', 'passwords')->middleware('throttle:20,10,r6');
    });
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'invite'])->middleware('throttle:30,60,r7');
    Route::post('/users/{user}/invitation', [UserController::class, 'resend'])->whereUuid('user')->middleware('throttle:30,60,r8');
    Route::post('/users/{user}/two-factor', [UserController::class, 'resetTwoFactor'])->whereUuid('user')->middleware('throttle:30,60,r9');
    Route::delete('/users/{user}', [UserController::class, 'remove'])->whereUuid('user');

    Route::get('/transfers/{transfer}/status', [TransferStatusController::class, 'show'])->whereUuid('transfer');
    Route::get('/runs/{run}/log', [TransferStatusController::class, 'log'])->whereUuid('run');
    Route::post('/transfers/{transfer}/check', [TransferActionController::class, 'check'])->whereUuid('transfer');
    Route::post('/transfers/{transfer}/launch', [TransferActionController::class, 'launch'])->whereUuid('transfer');
    Route::post('/transfers/{transfer}/sync', [TransferActionController::class, 'sync'])->whereUuid('transfer');
    Route::post('/transfers/{transfer}/stop', [TransferActionController::class, 'stop'])->whereUuid('transfer');
});
