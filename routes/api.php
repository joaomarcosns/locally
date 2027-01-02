<?php

use App\Http\Controllers\Api\V1\AuditEventController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\DeliveryController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\KeyController;
use App\Http\Controllers\Api\V1\KeyScreenshotController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\StatusController;
use Illuminate\Support\Facades\Route;

Route::get('status', StatusController::class)->name('api.v1.status');
Route::get('delivery/{key}/{locale}', DeliveryController::class)->middleware('throttle:delivery')->name('api.v1.delivery');

// Each group authenticates the token for one scope, then rate-limits that token.
Route::prefix('projects/{project}')->name('api.v1.')->group(function () {
    Route::middleware(['api.token:translations:read', 'throttle:api-token'])->group(function () {
        Route::get('/', [ProjectController::class, 'show'])->name('projects.show');
        Route::get('locales/{locale}/translations', ExportController::class)->name('translations.export');
        Route::get('keys', [KeyController::class, 'index'])->name('keys.index');
        Route::get('keys/{key}', [KeyController::class, 'show'])->name('keys.show');
        Route::get('branches', [BranchController::class, 'index'])->name('branches.index');
        Route::get('branches/merge', [BranchController::class, 'preview'])->name('branches.preview');
    });

    Route::middleware(['api.token:translations:write', 'throttle:api-token'])->group(function () {
        Route::post('keys', [KeyController::class, 'store'])->name('keys.store');
        Route::patch('keys/{key}', [KeyController::class, 'update'])->name('keys.update');
        Route::put('keys/{key}/translations/{locale}', [KeyController::class, 'updateTranslation'])->name('translations.update');
        Route::post('keys/{key}/translations/{locale}/state', [KeyController::class, 'updateState'])->name('translations.state');
        Route::post('branches/merge', [BranchController::class, 'merge'])->name('branches.merge');
        Route::post('imports', [ImportController::class, 'store'])->name('imports.store');
        Route::get('imports/{import}', [ImportController::class, 'show'])->name('imports.show');
    });

    Route::middleware(['api.token:keys:delete', 'throttle:api-token'])->group(function () {
        Route::delete('keys/{key}', [KeyController::class, 'destroy'])->name('keys.destroy');
        Route::post('keys/{key}/restore', [KeyController::class, 'restore'])->name('keys.restore');
        Route::delete('branches', [BranchController::class, 'destroy'])->name('branches.destroy');
    });

    Route::middleware(['api.token:screenshots:write', 'throttle:api-token'])->group(function () {
        Route::post('keys/{key}/screenshots', [KeyScreenshotController::class, 'store'])->name('screenshots.store');
    });

    Route::middleware(['api.token:audit:read', 'throttle:api-token'])->group(function () {
        Route::get('audit-events', [AuditEventController::class, 'index'])->name('audit-events.index');
    });
});
