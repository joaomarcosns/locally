<?php

namespace App\GitHub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The GitHub REST API, as a GitHub App. Tokens travel in headers only and no method puts a token, the private key
 * or a response body in an exception message, so failures can be logged and shown.
 *
 * @throws GitHubException
 */
class GitHubClient
{
    /** Off until the server has a GitHub App: an app ID, its private key and its OAuth client. */
    public static function configured(): bool
    {
        return filled(config('services.github.app_id')) && filled(config('services.github.private_key'))
            && filled(config('services.github.client_id')) && filled(config('services.github.client_secret'));
    }

    /** Where a person installs the app on more repositories, when the server names it. */
    public static function installUrl(): ?string
    {
        $slug = (string) config('services.github.app_slug');

        return $slug !== '' ? rtrim((string) config('services.github.web_url'), '/')."/apps/{$slug}/installations/new" : null;
    }

    /** GitHub's sign-in page, which sends the person back to the callback with a one-time code and $state. */
    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return rtrim((string) config('services.github.web_url'), '/').'/login/oauth/authorize?'.http_build_query([
            'client_id' => config('services.github.client_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);
    }

    /** The signed-in person's token for the one-time code. Used once, to check what they can reach, and never kept. */
    public function userToken(string $code): string
    {
        $response = $this->send(fn () => Http::timeout(15)->withoutRedirecting()->acceptJson()
            ->asForm()
            ->post(rtrim((string) config('services.github.web_url'), '/').'/login/oauth/access_token', [
                'client_id' => config('services.github.client_id'),
                'client_secret' => config('services.github.client_secret'),
                'code' => $code,
            ]));

        $token = $response->successful() ? $response->json('access_token') : null;

        if (! is_string($token) || $token === '') {
            throw new GitHubException('The GitHub sign-in failed.', $response->status());
        }

        return $token;
    }

    /**
     * The app installation through which the signed-in person reaches $repository, or null. GitHub lists only
     * installations and repositories the person can access, so this is what authorizes the binding.
     */
    public function installationFor(string $userToken, string $repository): ?int
    {
        // shortcut: the first 100 installations and 100 repositories of each; page through them if people need more.
        $installations = $this->json($this->api($userToken)->get('/user/installations', ['per_page' => 100]), 'Listing installations');

        foreach ($installations['installations'] ?? [] as $installation) {
            $repositories = $this->json($this->api($userToken)->get("/user/installations/{$installation['id']}/repositories", ['per_page' => 100]), 'Listing repositories');

            foreach ($repositories['repositories'] ?? [] as $candidate) {
                // GitHub also lists repositories the person may only read: binding needs their write access.
                if (strcasecmp((string) $candidate['full_name'], $repository) === 0 && ($candidate['permissions']['push'] ?? false) === true) {
                    return (int) $installation['id'];
                }
            }
        }

        return null;
    }

    /**
     * A token for one installation, valid for an hour.
     *
     * @throws InstallationRevoked when the installation was removed (404) or suspended (403 saying so)
     */
    public function installationToken(int $installationId): string
    {
        $response = $this->send(fn () => $this->api($this->appJwt())->post("/app/installations/{$installationId}/access_tokens"));

        // A 401 is a rejected app key and most 403s are rate limits: those retry instead of ending the connection.
        if ($response->status() === 404 || ($response->status() === 403 && str_contains(strtolower((string) $response->json('message')), 'suspended'))) {
            throw new InstallationRevoked("The GitHub App installation is gone: HTTP {$response->status()}.", $response->status());
        }

        return (string) $this->json($response, 'Creating an installation token')['token'];
    }

    /**
     * A branch's head commit and its tree, or null when it does not exist.
     *
     * @return array{sha: string, tree: string}|null
     */
    public function branch(string $token, string $repository, string $branch): ?array
    {
        $response = $this->send(fn () => $this->api($token)->get("/repos/{$repository}/branches/".rawurlencode($branch)));

        if ($response->status() === 404) {
            return null;
        }

        $body = $this->json($response, 'Reading a branch');

        return ['sha' => (string) $body['commit']['sha'], 'tree' => (string) $body['commit']['commit']['tree']['sha']];
    }

    /** The git blob SHA of a file on a branch, or null when it has none. */
    public function fileSha(string $token, string $repository, string $path, string $ref): ?string
    {
        $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));
        $response = $this->send(fn () => $this->api($token)->get("/repos/{$repository}/contents/{$encoded}", ['ref' => $ref]));

        if ($response->status() === 404) {
            return null;
        }

        return $this->json($response, 'Reading a file')['sha'] ?? null;
    }

    /** What GitHub would call $contents' SHA, so unchanged files are recognised without downloading them. */
    public static function blobSha(string $contents): string
    {
        return sha1('blob '.strlen($contents)."\0".$contents);
    }

    /**
     * One commit on top of $parent that writes every file.
     *
     * @param  array{sha: string, tree: string}  $parent
     * @param  array<string, string>  $files  contents by path
     * @return string the commit SHA
     */
    public function commit(string $token, string $repository, array $parent, array $files, string $message): string
    {
        $tree = $this->json($this->send(fn () => $this->api($token)->post("/repos/{$repository}/git/trees", [
            'base_tree' => $parent['tree'],
            'tree' => array_map(
                fn (string $path, string $contents) => ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'content' => $contents],
                array_keys($files), $files,
            ),
        ])), 'Writing the files');

        return (string) $this->json($this->send(fn () => $this->api($token)->post("/repos/{$repository}/git/commits", [
            'message' => $message,
            'tree' => $tree['sha'],
            'parents' => [$parent['sha']],
        ])), 'Creating the commit')['sha'];
    }

    public function createBranch(string $token, string $repository, string $branch, string $sha): void
    {
        $this->json($this->send(fn () => $this->api($token)->post("/repos/{$repository}/git/refs", ['ref' => "refs/heads/{$branch}", 'sha' => $sha])), 'Creating the branch');
    }

    /** Move a branch to $sha; without $force only forward, so a commit someone else pushed is never lost. */
    public function moveBranch(string $token, string $repository, string $branch, string $sha, bool $force): void
    {
        $this->json($this->send(fn () => $this->api($token)->patch("/repos/{$repository}/git/refs/heads/{$branch}", ['sha' => $sha, 'force' => $force])), 'Updating the branch');
    }

    /**
     * The open pull request from $head into $base, or null.
     *
     * @return array{number: int, url: string}|null
     */
    public function openPullRequest(string $token, string $repository, string $head, string $base): ?array
    {
        $owner = strstr($repository, '/', true);
        $pulls = $this->json($this->send(fn () => $this->api($token)->get("/repos/{$repository}/pulls", ['state' => 'open', 'head' => "{$owner}:{$head}", 'base' => $base])), 'Listing pull requests');

        return isset($pulls[0]) ? ['number' => (int) $pulls[0]['number'], 'url' => (string) $pulls[0]['html_url']] : null;
    }

    /** @return array{number: int, url: string} */
    public function createPullRequest(string $token, string $repository, string $head, string $base, string $title, string $body): array
    {
        $pull = $this->json($this->send(fn () => $this->api($token)->post("/repos/{$repository}/pulls", [
            'title' => $title, 'head' => $head, 'base' => $base, 'body' => $body,
        ])), 'Opening the pull request');

        return ['number' => (int) $pull['number'], 'url' => (string) $pull['html_url']];
    }

    private function api(string $token): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.github.api_url'), '/'))
            ->timeout(15)
            ->withoutRedirecting()
            ->withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'Locally']);
    }

    /** A JSON Web Token signed with the app's private key, valid for nine minutes, to ask for installation tokens. */
    private function appJwt(): string
    {
        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = time();
        $unsigned = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'
            .$encode((string) json_encode(['iat' => $now - 60, 'exp' => $now + 540, 'iss' => (string) config('services.github.app_id')]));
        // A key kept on one line in .env writes its line breaks as \n.
        $key = openssl_pkey_get_private(str_replace('\n', "\n", (string) config('services.github.private_key')));

        if ($key === false || ! openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new GitHubException('The GitHub App private key is not valid.');
        }

        return $unsigned.'.'.$encode($signature);
    }

    /** @param  callable(): Response  $request */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            // Guzzle's message quotes the request.
            throw new GitHubException('GitHub could not be reached.');
        }
    }

    /** @return array<mixed> */
    private function json(Response $response, string $step): array
    {
        if (! $response->successful()) {
            throw new GitHubException("{$step} failed: HTTP {$response->status()}.", $response->status());
        }

        return (array) $response->json();
    }
}
