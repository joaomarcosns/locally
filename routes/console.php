<?php

use App\Actions\Notifications\SendReviewDigests;
use App\Actions\Translations\ExportTranslations;
use App\Models\TeamInvitation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');

Artisan::command('locally:review-digest', function (SendReviewDigests $digests) {
    $this->info("Queued {$digests->handle()} review digest e-mails.");
})->purpose('E-mail reviewers what waits in their review queues');

Schedule::command('locally:review-digest')->dailyAt('08:00')->description('E-mail the daily review digest');

Artisan::command('locally:prune-archives', function () {
    $this->info('Deleted '.ExportTranslations::pruneArchives().' expired archives.');
})->purpose('Delete "download all languages" archives whose 24-hour link has expired');

Schedule::command('locally:prune-archives')->hourly()->description('Delete expired export archives');
