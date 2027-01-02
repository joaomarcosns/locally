<?php

namespace App\Jobs;

use App\Actions\GitHub\SyncGitHubPullRequest;
use App\GitHub\GitHubException;
use App\Models\GitHubConnection;
use App\Models\Project;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Commit a project's approved translations to its GitHub pull request (SyncGitHubPullRequest).
 *
 * Approvals queue it with a delay, and while one waits no other is queued for the connection, so the approvals of
 * that window go into one commit. The wait ends when the run starts, so an approval during a run queues the next
 * one. Runs never overlap per connection, and each retried run starts from GitHub's current state.
 */
class SyncGitHub implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    /** A lock a lost job left behind stops holding back new approvals after this long. */
    public int $uniqueFor = 900;

    public function __construct(public string $connectionId) {}

    /** After an approval on main commits, when the project has a working connection. */
    public static function queueFor(Project $project): void
    {
        $connection = GitHubConnection::where('project_id', $project->id)->where('status', 'active')->first();

        if ($connection !== null) {
            self::dispatch($connection->id)->delay(now()->addSeconds((int) config('services.github.batch_seconds')))->afterCommit();
        }
    }

    public function uniqueId(): string
    {
        return $this->connectionId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->connectionId))->releaseAfter(30)->expireAfter(600)];
    }

    public function handle(SyncGitHubPullRequest $sync): void
    {
        $connection = GitHubConnection::find($this->connectionId);

        // Disconnected, or waiting for someone to reconnect a revoked installation.
        if ($connection === null || $connection->status !== 'active') {
            return;
        }

        try {
            $sync->handle($connection);
        } catch (GitHubException $exception) {
            // The message holds the step and HTTP status only (GitHubClient).
            $connection->update(['last_error' => $exception->getMessage()]);

            throw $exception;
        }
    }
}
