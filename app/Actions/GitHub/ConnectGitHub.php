<?php

namespace App\Actions\GitHub;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\GitHub\GitHubClient;
use App\GitHub\InstallationRevoked;
use App\Models\GitHubConnection;
use App\Models\Project;
use App\Support\TranslationFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ConnectGitHub
{
    public function __construct(private AuditRecorder $audit, private GitHubClient $github) {}

    /**
     * Bind the project to one repository, base branch and file layout, through the GitHub App installation that
     * the signed-in person ($userToken, used here only) can reach the repository with. No token is stored.
     *
     * @throws InvalidArgumentException when the input is not valid, the project is already connected, or neither
     *                                  the person nor the app reaches the repository and branch
     */
    public function handle(Project $project, string $userToken, string $repository, string $baseBranch, string $path, string $format, Actor $actor): GitHubConnection
    {
        $headBranch = "locally/{$project->slug}";

        if (preg_match(GitHubConnection::REPOSITORY_PATTERN, $repository) !== 1) {
            throw new InvalidArgumentException('Name the repository as owner/name.');
        }

        if (preg_match(GitHubConnection::BRANCH_PATTERN, $baseBranch) !== 1 || $baseBranch === $headBranch) {
            throw new InvalidArgumentException('The base branch name is not valid.');
        }

        if ($error = GitHubConnection::pathError($path)) {
            throw new InvalidArgumentException($error);
        }

        if (! array_key_exists($format, TranslationFile::FORMATS)) {
            throw new InvalidArgumentException('Choose a known file format.');
        }

        if (GitHubConnection::where('project_id', $project->id)->exists()) {
            throw new InvalidArgumentException('Disconnect the connected repository first.');
        }

        $installationId = $this->github->installationFor($userToken, $repository)
            ?? throw new InvalidArgumentException('Install the GitHub App on that repository, and connect with an account that can push to it.');

        try {
            $token = $this->github->installationToken($installationId);
        } catch (InstallationRevoked) {
            throw new InvalidArgumentException('The GitHub App installation is suspended.');
        }

        if ($this->github->branch($token, $repository, $baseBranch) === null) {
            throw new InvalidArgumentException('The base branch was not found in the repository.');
        }

        return DB::transaction(function () use ($project, $installationId, $repository, $baseBranch, $headBranch, $path, $format, $actor) {
            $connection = GitHubConnection::create([
                'project_id' => $project->id,
                'installation_id' => $installationId,
                'repository' => $repository,
                'base_branch' => $baseBranch,
                'head_branch' => $headBranch,
                'path' => $path,
                'format' => $format,
                'status' => 'active',
            ]);

            $this->audit->record(
                action: 'github.connected',
                actor: $actor,
                subject: ['type' => 'github_connection', 'id' => $connection->id, 'label' => $connection->label()],
                changes: AuditRecorder::diff([], self::audited($connection)),
                teamId: $project->team_id,
                projectId: $project->id,
            );

            return $connection;
        });
    }

    /**
     * What the audit log keeps of a connection: never a token.
     *
     * @return array<string, mixed>
     */
    public static function audited(GitHubConnection $connection): array
    {
        return [
            'repository' => $connection->repository,
            'base_branch' => $connection->base_branch,
            'path' => $connection->path,
            'format' => $connection->format,
        ];
    }
}
