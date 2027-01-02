<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocsController;
use App\Http\Controllers\Projects\ActivityController;
use App\Http\Controllers\Projects\ApiTokenController;
use App\Http\Controllers\Projects\GitHubController;
use App\Http\Controllers\Projects\GlossaryController;
use App\Http\Controllers\Projects\ProgressController;
use App\Http\Controllers\Projects\ProjectController;
use App\Http\Controllers\Projects\ReleaseController;
use App\Http\Controllers\Projects\WebhookController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Translations\BranchController;
use App\Http\Controllers\Translations\ImportController;
use App\Http\Controllers\Translations\KeyCommentController;
use App\Http\Controllers\Translations\KeyContextController;
use App\Http\Controllers\Translations\KeyHistoryController;
use App\Http\Controllers\Translations\KeyScreenshotController;
use App\Http\Controllers\Translations\ReviewController;
use App\Http\Controllers\Translations\TranslationController;
use App\Http\Middleware\EnsureTeamMembership;
use App\Support\DeveloperDocs;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// /docs/api and /docs/api.json stay with Scramble: only the known slugs match here.
Route::get('docs/{page?}', [DocsController::class, 'show'])
    ->whereIn('page', array_keys(DeveloperDocs::PAGES))
    ->name('docs.show');

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('activity', [ActivityController::class, 'team'])->middleware(EnsureTeamMembership::class.':admin')->name('team.activity');
        Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
        Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
        Route::get('projects/{project}/settings', [ProjectController::class, 'settings'])->name('projects.settings');
        Route::put('projects/{project}/locale-access/{member}', [ProjectController::class, 'localeAccess'])->name('projects.locale-access');
        Route::put('projects/{project}/delivery', [ProjectController::class, 'delivery'])->name('projects.delivery');
        Route::put('projects/{project}/fallbacks', [ProjectController::class, 'fallbacks'])->name('projects.fallbacks');
        Route::post('projects/{project}/releases', [ReleaseController::class, 'store'])->middleware('throttle:10,1')->name('releases.store');
        Route::delete('projects/{project}/releases/{release}', [ReleaseController::class, 'destroy'])->name('releases.destroy');
        Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
        Route::get('projects/{project}', [TranslationController::class, 'show'])->name('projects.show');
        Route::post('projects/{project}/keys', [TranslationController::class, 'storeKey'])->name('keys.store');
        Route::get('projects/{project}/branches/merge', [BranchController::class, 'preview'])->name('branches.preview');
        Route::post('projects/{project}/branches/merge', [BranchController::class, 'merge'])->name('branches.merge');
        Route::delete('projects/{project}/branches', [BranchController::class, 'destroy'])->name('branches.destroy');
        Route::post('projects/{project}/keys/suggest', [TranslationController::class, 'suggest'])->middleware('throttle:20,1')->name('keys.suggest');
        Route::get('projects/{project}/ai-translate', [TranslationController::class, 'aiEstimate'])->name('ai-translate.estimate');
        Route::post('projects/{project}/ai-translate', [TranslationController::class, 'aiTranslate'])->middleware('throttle:5,1')->name('ai-translate.store');
        Route::delete('projects/{project}/keys/{key}', [TranslationController::class, 'destroyKey'])->name('keys.destroy');
        Route::post('projects/{project}/keys/{key}/presence', [TranslationController::class, 'presence'])->middleware('throttle:60,1')->name('keys.presence');
        Route::get('projects/{project}/keys/{key}/history', KeyHistoryController::class)->name('keys.history');
        Route::get('projects/{project}/keys/{key}/context', KeyContextController::class)->name('keys.context');
        Route::get('projects/{project}/keys/{key}/screenshots', [KeyScreenshotController::class, 'index'])->name('keys.screenshots.index');
        Route::post('projects/{project}/keys/{key}/screenshots', [KeyScreenshotController::class, 'store'])->middleware('throttle:30,1')->name('keys.screenshots.store');
        Route::get('projects/{project}/keys/{key}/screenshots/{screenshot}', [KeyScreenshotController::class, 'show'])->name('keys.screenshots.show');
        Route::delete('projects/{project}/keys/{key}/screenshots/{screenshot}', [KeyScreenshotController::class, 'destroy'])->name('keys.screenshots.destroy');
        Route::get('projects/{project}/keys/{key}/comments', [KeyCommentController::class, 'index'])->name('keys.comments.index');
        Route::post('projects/{project}/keys/{key}/comments', [KeyCommentController::class, 'store'])->middleware('throttle:30,1')->name('keys.comments.store');
        Route::delete('projects/{project}/keys/{key}/comments/{comment}', [KeyCommentController::class, 'destroy'])->name('keys.comments.destroy');
        Route::get('projects/{project}/glossary', [GlossaryController::class, 'index'])->name('projects.glossary');
        Route::post('projects/{project}/glossary', [GlossaryController::class, 'store'])->name('glossary.store');
        Route::put('projects/{project}/glossary/{term}', [GlossaryController::class, 'update'])->name('glossary.update');
        Route::delete('projects/{project}/glossary/{term}', [GlossaryController::class, 'destroy'])->name('glossary.destroy');
        Route::patch('projects/{project}/keys/{key}', [TranslationController::class, 'updateKey'])->name('keys.update');
        Route::post('projects/{project}/deleted-keys/{event}/restore', [TranslationController::class, 'restoreKey'])->name('keys.restore');
        Route::put('projects/{project}/keys/{key}/translations/{locale}', [TranslationController::class, 'update'])->name('translations.update');
        Route::get('projects/{project}/review', [ReviewController::class, 'index'])->name('projects.review');
        Route::get('projects/{project}/activity', [ActivityController::class, 'index'])->name('projects.activity');
        Route::get('projects/{project}/progress', ProgressController::class)->name('projects.progress');
        Route::get('projects/{project}/tokens', [ApiTokenController::class, 'index'])->name('projects.tokens');
        Route::post('projects/{project}/tokens', [ApiTokenController::class, 'store'])->name('tokens.store');
        Route::delete('projects/{project}/tokens/{token}', [ApiTokenController::class, 'destroy'])->name('tokens.destroy');
        Route::get('projects/{project}/webhooks', [WebhookController::class, 'index'])->name('projects.webhooks');
        Route::post('projects/{project}/webhooks', [WebhookController::class, 'store'])->name('webhooks.store');
        Route::delete('projects/{project}/webhooks/{webhook}', [WebhookController::class, 'destroy'])->name('webhooks.destroy');
        Route::post('projects/{project}/github', [GitHubController::class, 'store'])->middleware('throttle:10,1')->name('github.store');
        Route::delete('projects/{project}/github', [GitHubController::class, 'destroy'])->name('github.destroy');
        Route::get('projects/{project}/import', [ImportController::class, 'index'])->name('projects.import');
        Route::post('projects/{project}/imports', [ImportController::class, 'store'])->name('imports.store');
        Route::post('projects/{project}/imports/preview', [ImportController::class, 'preview'])->name('imports.preview');
        Route::get('projects/{project}/export/{locale}', [ImportController::class, 'export'])->name('projects.export');
        Route::post('projects/{project}/archives', [ImportController::class, 'archive'])->middleware('throttle:5,1')->name('archives.store');
        Route::get('projects/{project}/archives/{archive}', [ImportController::class, 'downloadArchive'])->whereUuid('archive')->middleware('signed')->name('archives.download');
        Route::post('projects/{project}/keys/{key}/translations/{locale}/approve', [ReviewController::class, 'approve'])->name('translations.approve');
        Route::post('projects/{project}/review', [ReviewController::class, 'reviewSelected'])->name('translations.review-selected');
    });

Route::middleware(['auth'])->group(function () {
    // The GitHub App's callback URL: GitHub sends the person back here after signing in.
    Route::get('github/callback', [GitHubController::class, 'callback'])->name('github.callback');
    Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');
});

require __DIR__.'/settings.php';
