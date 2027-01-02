<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A project's GitHub repository: approved translations go to one pull request against its base branch. See
 * docs/architecture/backend.md#github-pull-requests. No credential is stored: each sync asks GitHub for a
 * short-lived installation token.
 *
 * @property string $id
 * @property string $project_id
 * @property int $installation_id the GitHub App installation that can reach the repository
 * @property string $repository "owner/name"
 * @property string $base_branch
 * @property string $head_branch the branch Locally commits to, "locally/<project slug>" when connected
 * @property string $path the file of each language, with {locale}: "lang/{locale}.json"
 * @property string $format a TranslationFile format
 * @property string $status active, or revoked when the installation no longer reaches the repository
 * @property int|null $pull_request_number the open pull request, or the last one
 * @property string|null $pull_request_url
 * @property string|null $last_error
 * @property Carbon|null $last_synced_at
 */
#[Fillable(['project_id', 'installation_id', 'repository', 'base_branch', 'head_branch', 'path', 'format', 'status', 'pull_request_number', 'pull_request_url', 'last_error', 'last_synced_at'])]
class GitHubConnection extends Model
{
    public const REPOSITORY_PATTERN = '#^[A-Za-z0-9-]{1,39}/[A-Za-z0-9._-]{1,100}$#D';

    /** A git branch name: no "..", "//", leading "/" or "-", trailing "/", "." or ".lock". */
    public const BRANCH_PATTERN = '#^(?!/|-)(?!.*\.\.)(?!.*//)[A-Za-z0-9._/-]{1,200}(?<!/|\.lock|\.)$#D';

    protected $table = 'github_connections';

    protected function casts(): array
    {
        return ['installation_id' => 'integer', 'pull_request_number' => 'integer', 'last_synced_at' => 'datetime'];
    }

    public function label(): string
    {
        return $this->repository;
    }

    /**
     * Why a file layout is refused, or null: a relative path inside the repository with {locale} once, and no
     * empty, ".", ".." or ".git" part, so no language file can be written outside the layout.
     */
    public static function pathError(string $path): ?string
    {
        if (strlen($path) > 200 || substr_count($path, '{locale}') !== 1) {
            return 'Put {locale} in the file path once.';
        }

        return self::resolvedPathError(str_replace('{locale}', 'locale', $path));
    }

    /**
     * The file of one language.
     *
     * @throws InvalidArgumentException when the locale would lead outside the layout
     */
    public function pathFor(string $locale): string
    {
        $path = str_replace('{locale}', $locale, $this->path);

        if (self::pathError($this->path) !== null || self::resolvedPathError($path) !== null) {
            throw new InvalidArgumentException('The file path is not valid.');
        }

        return $path;
    }

    private static function resolvedPathError(string $path): ?string
    {
        if (preg_match('#^[A-Za-z0-9._/-]+$#D', $path) !== 1) {
            return 'Use letters, digits, ".", "_", "-" and "/" in the file path.';
        }

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || strcasecmp($part, '.git') === 0) {
                return 'Use a path inside the repository, without empty, "." or ".." parts.';
            }
        }

        return null;
    }
}
