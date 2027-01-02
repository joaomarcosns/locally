<?php

namespace Tests\Support;

use App\GitHub\GitHubClient;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A small in-memory GitHub behind Http::fake: one repository with branches, commits and trees, pull requests,
 * an app installation and the OAuth sign-in. Only the endpoints GitHubClient calls, with GitHub's status codes.
 */
class FakeGitHub
{
    public const USER_TOKEN = 'gho_fakeUserToken123';

    public const INSTALLATION_TOKEN = 'ghs_fakeInstallationToken456';

    public const CLIENT_SECRET = 'fake-client-secret-789';

    public const CODE = 'fake-oauth-code';

    public const INSTALLATION = 42;

    public string $repository = 'acme/app';

    /** @var array<string, bool> repositories the signed-in person reaches through the installation, with write access or not */
    public array $userRepositories = ['acme/app' => true];

    public bool $revoked = false;

    /** @var array<string, int> "METHOD /path" => how many of the next such requests answer HTTP 500 */
    public array $failures = [];

    /** @var array<string, string> branch => commit */
    public array $branches = [];

    /** @var array<string, array{tree: string, parents: list<string>}> */
    public array $commits = [];

    /** @var array<string, array<string, string>> tree => contents by path */
    public array $trees = [];

    /** @var list<array{number: int, head: string, base: string, state: string, title: string}> */
    public array $pulls = [];

    /** @var list<string> "METHOD /path" of every request */
    public array $requests = [];

    public string $privateKey;

    private int $ids = 0;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $this->privateKey = $privateKey;

        config([
            'services.github.app_id' => '1234',
            'services.github.app_slug' => 'locally-test',
            'services.github.private_key' => $this->privateKey,
            'services.github.client_id' => 'Iv1.fakeclient',
            'services.github.client_secret' => self::CLIENT_SECRET,
            'services.github.api_url' => 'https://api.github.test',
            'services.github.web_url' => 'https://github.test',
        ]);

        $this->branches['main'] = $this->newCommit(['README.md' => "# App\n", 'lang/en.json' => "{}\n"], []);

        Http::fake(fn (Request $request) => $this->answer($request));
    }

    /** @return array<string, string> */
    public function files(string $branch): array
    {
        return $this->trees[$this->commits[$this->branches[$branch]]['tree']];
    }

    /** @return list<array{number: int, head: string, base: string, state: string, title: string}> */
    public function openPulls(): array
    {
        return array_values(array_filter($this->pulls, fn (array $pull) => $pull['state'] === 'open'));
    }

    /** Merge a pull request as GitHub's button does: its files land on the base branch. */
    public function merge(int $number): void
    {
        foreach ($this->pulls as $index => $pull) {
            if ($pull['number'] === $number) {
                $head = $this->branches[$pull['head']];
                $this->branches[$pull['base']] = $this->newCommit($this->trees[$this->commits[$head]['tree']], [$this->branches[$pull['base']], $head]);
                $this->pulls[$index]['state'] = 'closed';
            }
        }
    }

    /** Someone pushes straight to a branch. */
    public function push(string $branch, array $files): void
    {
        $this->branches[$branch] = $this->newCommit([...$this->files($branch), ...$files], [$this->branches[$branch]]);
    }

    public function count(string $request): int
    {
        return count(array_filter($this->requests, fn (string $made) => $made === $request));
    }

    /** @param  array<string, string>  $files */
    private function newCommit(array $files, array $parents): string
    {
        $tree = 'tree'.(++$this->ids);
        $this->trees[$tree] = $files;
        $commit = sprintf('%040d', ++$this->ids);
        $this->commits[$commit] = ['tree' => $tree, 'parents' => $parents];

        return $commit;
    }

    private function answer(Request $request): PromiseInterface
    {
        $url = parse_url($request->url());
        $path = rawurldecode($url['path'] ?? '/');
        $method = $request->method();
        parse_str($url['query'] ?? '', $query);
        $this->requests[] = "{$method} {$path}";

        if (($this->failures["{$method} {$path}"] ?? 0) > 0) {
            $this->failures["{$method} {$path}"]--;

            return Http::response(['message' => 'Server Error'], 500);
        }

        if ($url['host'] === 'github.test') {
            return $request['code'] === self::CODE && $request['client_secret'] === self::CLIENT_SECRET
                ? Http::response(['access_token' => self::USER_TOKEN, 'token_type' => 'bearer'])
                : Http::response(['error' => 'bad_verification_code']);
        }

        $token = substr($request->header('Authorization')[0] ?? '', 7);

        if (str_starts_with($path, '/user/')) {
            if ($token !== self::USER_TOKEN) {
                return Http::response(['message' => 'Bad credentials'], 401);
            }

            return $path === '/user/installations'
                ? Http::response(['installations' => [['id' => self::INSTALLATION]]])
                : Http::response(['repositories' => array_map(fn (string $name, bool $push) => ['full_name' => $name, 'permissions' => ['pull' => true, 'push' => $push]], array_keys($this->userRepositories), $this->userRepositories)]);
        }

        if ($path === '/app/installations/'.self::INSTALLATION.'/access_tokens') {
            if (! $this->validJwt($token)) {
                return Http::response(['message' => 'A JSON web token could not be decoded'], 401);
            }

            return $this->revoked
                ? Http::response(['message' => 'Not Found'], 404)
                : Http::response(['token' => self::INSTALLATION_TOKEN], 201);
        }

        if ($token !== self::INSTALLATION_TOKEN || $this->revoked) {
            return Http::response(['message' => 'Bad credentials'], 401);
        }

        $repo = "/repos/{$this->repository}";
        $body = $request->data();

        return match (true) {
            $method === 'GET' && str_starts_with($path, "$repo/branches/") => $this->branch(substr($path, strlen("$repo/branches/"))),
            $method === 'GET' && str_starts_with($path, "$repo/contents/") => $this->content(substr($path, strlen("$repo/contents/")), (string) ($query['ref'] ?? '')),
            $method === 'POST' && $path === "$repo/git/trees" => $this->tree($body),
            $method === 'POST' && $path === "$repo/git/commits" => $this->commit($body),
            $method === 'POST' && $path === "$repo/git/refs" => $this->createRef($body),
            $method === 'PATCH' && str_starts_with($path, "$repo/git/refs/heads/") => $this->updateRef(substr($path, strlen("$repo/git/refs/heads/")), $body),
            $method === 'GET' && $path === "$repo/pulls" => $this->listPulls($query),
            $method === 'POST' && $path === "$repo/pulls" => $this->createPull($body),
            default => Http::response(['message' => 'Not Found'], 404),
        };
    }

    private function validJwt(string $jwt): bool
    {
        $parts = explode('.', $jwt);

        if (count($parts) !== 3) {
            return false;
        }

        $public = openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey))['key'];
        $signature = base64_decode(strtr($parts[2], '-_', '+/'));
        $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);

        return openssl_verify("{$parts[0]}.{$parts[1]}", $signature, $public, OPENSSL_ALGO_SHA256) === 1
            && $claims['iss'] === '1234' && $claims['exp'] > time();
    }

    private function branch(string $name): PromiseInterface
    {
        if (! isset($this->branches[$name])) {
            return Http::response(['message' => 'Branch not found'], 404);
        }

        $sha = $this->branches[$name];

        return Http::response(['name' => $name, 'commit' => ['sha' => $sha, 'commit' => ['tree' => ['sha' => $this->commits[$sha]['tree']]]]]);
    }

    private function content(string $path, string $ref): PromiseInterface
    {
        $contents = isset($this->branches[$ref]) ? ($this->files($ref)[$path] ?? null) : null;

        return $contents === null
            ? Http::response(['message' => 'Not Found'], 404)
            : Http::response(['path' => $path, 'sha' => GitHubClient::blobSha($contents)]);
    }

    private function tree(array $body): PromiseInterface
    {
        $files = $this->trees[$body['base_tree']];

        foreach ($body['tree'] as $entry) {
            $files[$entry['path']] = $entry['content'];
        }

        $tree = 'tree'.(++$this->ids);
        $this->trees[$tree] = $files;

        return Http::response(['sha' => $tree], 201);
    }

    private function commit(array $body): PromiseInterface
    {
        $commit = sprintf('%040d', ++$this->ids);
        $this->commits[$commit] = ['tree' => $body['tree'], 'parents' => $body['parents']];

        return Http::response(['sha' => $commit], 201);
    }

    private function createRef(array $body): PromiseInterface
    {
        $branch = substr($body['ref'], strlen('refs/heads/'));

        if (isset($this->branches[$branch])) {
            return Http::response(['message' => 'Reference already exists'], 422);
        }

        $this->branches[$branch] = $body['sha'];

        return Http::response(['ref' => $body['ref']], 201);
    }

    private function updateRef(string $branch, array $body): PromiseInterface
    {
        if (! isset($this->branches[$branch])) {
            return Http::response(['message' => 'Reference does not exist'], 422);
        }

        if (! $body['force'] && ! in_array($this->branches[$branch], $this->commits[$body['sha']]['parents'], true)) {
            return Http::response(['message' => 'Update is not a fast forward'], 422);
        }

        $this->branches[$branch] = $body['sha'];

        return Http::response(['ref' => "refs/heads/{$branch}"]);
    }

    /** @param  array<string, mixed>  $query */
    private function listPulls(array $query): PromiseInterface
    {
        $owner = strstr($this->repository, '/', true);
        $found = array_filter($this->openPulls(), fn (array $pull) => "{$owner}:{$pull['head']}" === ($query['head'] ?? null) && $pull['base'] === ($query['base'] ?? null));

        return Http::response(array_values(array_map(fn (array $pull) => ['number' => $pull['number'], 'html_url' => "https://github.test/{$this->repository}/pull/{$pull['number']}"], $found)));
    }

    private function createPull(array $body): PromiseInterface
    {
        foreach ($this->openPulls() as $pull) {
            if ($pull['head'] === $body['head']) {
                return Http::response(['message' => 'A pull request already exists'], 422);
            }
        }

        $number = count($this->pulls) + 1;
        $this->pulls[] = ['number' => $number, 'head' => $body['head'], 'base' => $body['base'], 'state' => 'open', 'title' => $body['title']];

        return Http::response(['number' => $number, 'html_url' => "https://github.test/{$this->repository}/pull/{$number}"], 201);
    }
}
