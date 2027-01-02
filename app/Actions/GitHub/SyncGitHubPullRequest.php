<?php

namespace App\Actions\GitHub;

use App\Actions\Translations\ExportTranslations;
use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\GitHub\InstallationRevoked;
use App\Models\GitHubConnection;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

class SyncGitHubPullRequest
{
    public function __construct(private AuditRecorder $audit, private GitHubClient $github, private ExportTranslations $export) {}

    /**
     * Bring the connection's pull request up to date with the approved texts of main. Every run starts from what
     * GitHub holds now, not from what an earlier run did, so a repeated or retried run repeats nothing: files
     * that already match are not committed, an open pull request is reused, and one merged or closed since is
     * followed by a new one from the base branch. The SyncGitHub job runs one at a time per connection.
     *
     * @return 'opened'|'updated'|'unchanged'|'revoked'
     *
     * @throws GitHubException when GitHub fails; the job retries
     */
    public function handle(GitHubConnection $connection): string
    {
        $project = Project::find($connection->project_id);

        if ($project === null) {
            return 'unchanged';
        }

        try {
            $token = $this->github->installationToken($connection->installation_id);
        } catch (InstallationRevoked) {
            $this->revoke($project, $connection);

            return 'revoked';
        }

        $files = $this->files($project, $connection);
        $repository = $connection->repository;
        $pull = $this->github->openPullRequest($token, $repository, $connection->head_branch, $connection->base_branch);

        if ($pull === null) {
            $base = $this->github->branch($token, $repository, $connection->base_branch)
                ?? throw new GitHubException('The base branch was not found.', 404);
            $changed = $this->changed($token, $connection, $files, $connection->base_branch);

            if ($changed === []) {
                $this->synced($connection);

                return 'unchanged';
            }

            // A branch left by an earlier pull request starts again from the base branch.
            $sha = $this->github->commit($token, $repository, $base, $changed, $this->message($changed));

            if ($this->github->branch($token, $repository, $connection->head_branch) === null) {
                $this->github->createBranch($token, $repository, $connection->head_branch, $sha);
            } else {
                $this->github->moveBranch($token, $repository, $connection->head_branch, $sha, force: true);
            }

            $pull = $this->github->createPullRequest(
                $token, $repository, $connection->head_branch, $connection->base_branch,
                'Update translations from Locally',
                "Approved translations of {$project->name}, kept up to date by Locally until this pull request is merged.",
            );
            $this->record($project, $connection, 'github.pull_request_opened', $pull, array_keys($changed));

            return 'opened';
        }

        $head = $this->github->branch($token, $repository, $connection->head_branch)
            ?? throw new GitHubException('The pull request branch was not found.', 404);
        $changed = $this->changed($token, $connection, $files, $connection->head_branch);

        if ($changed === []) {
            // An earlier run opened this pull request and failed before recording it.
            if ($pull['number'] !== $connection->pull_request_number) {
                $this->record($project, $connection, 'github.pull_request_opened', $pull, []);

                return 'opened';
            }

            $this->synced($connection);

            return 'unchanged';
        }

        $sha = $this->github->commit($token, $repository, $head, $changed, $this->message($changed));
        $this->github->moveBranch($token, $repository, $connection->head_branch, $sha, force: false);
        $this->record($project, $connection, $pull['number'] === $connection->pull_request_number ? 'github.pull_request_updated' : 'github.pull_request_opened', $pull, array_keys($changed));

        return 'updated';
    }

    /**
     * The file of every target language with an approved text, by path. The base language file belongs to the
     * developers, so Locally never writes it.
     *
     * @return array<string, string>
     */
    private function files(Project $project, GitHubConnection $connection): array
    {
        $files = [];

        foreach ($project->locales as $locale) {
            if ($locale !== $project->base_locale && ($contents = $this->export->approvedFile($project, $locale, $connection->format)) !== null) {
                $files[$connection->pathFor($locale)] = $contents;
            }
        }

        return $files;
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, string> the files that differ from the branch
     */
    private function changed(string $token, GitHubConnection $connection, array $files, string $ref): array
    {
        return array_filter(
            $files,
            fn (string $contents, string $path) => $this->github->fileSha($token, $connection->repository, $path, $ref) !== GitHubClient::blobSha($contents),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** @param  array<string, string>  $changed */
    private function message(array $changed): string
    {
        return "Update approved translations\n\n".implode("\n", array_map(fn (string $path) => "- {$path}", array_keys($changed)));
    }

    /**
     * @param  array{number: int, url: string}  $pull
     * @param  list<string>  $paths
     */
    private function record(Project $project, GitHubConnection $connection, string $action, array $pull, array $paths): void
    {
        DB::transaction(function () use ($project, $connection, $action, $pull, $paths) {
            $before = $connection->pull_request_number;
            $connection->update([
                'pull_request_number' => $pull['number'],
                'pull_request_url' => $pull['url'],
                'last_error' => null,
                'last_synced_at' => now(),
            ]);

            $this->audit->record(
                action: $action,
                actor: Actor::system(),
                subject: ['type' => 'github_connection', 'id' => $connection->id, 'label' => $connection->label()],
                changes: AuditRecorder::diff(
                    ['pull_request' => $action === 'github.pull_request_opened' ? $before : null, 'files' => null],
                    ['pull_request' => $action === 'github.pull_request_opened' ? $pull['number'] : null, 'files' => $paths === [] ? null : $paths],
                ),
                teamId: $project->team_id,
                projectId: $project->id,
            );
        });
    }

    private function synced(GitHubConnection $connection): void
    {
        $connection->update(['last_error' => null, 'last_synced_at' => now()]);
    }

    /** Recorded once, however often the job runs before someone reconnects. */
    private function revoke(Project $project, GitHubConnection $connection): void
    {
        DB::transaction(function () use ($project, $connection) {
            $matched = GitHubConnection::where('_id', $connection->id)->where('status', 'active')
                ->update(['status' => 'revoked', 'last_error' => 'The GitHub App installation was removed or suspended.']);

            if ($matched === 0) {
                return;
            }

            $this->audit->record(
                action: 'github.revoked',
                actor: Actor::system(),
                subject: ['type' => 'github_connection', 'id' => $connection->id, 'label' => $connection->label()],
                changes: AuditRecorder::diff(['status' => 'active'], ['status' => 'revoked']),
                teamId: $project->team_id,
                projectId: $project->id,
            );
        });
    }
}
