<?php

use App\Actions\Notifications\SendReviewDigests;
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
