<?php

namespace App\Actions\Zenn;

use App\Exceptions\ZennPushException;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The GitHub Git Data API calls shared by every Zenn push: one commit per sync, written without force.
 */
class GitHubCommitter
{
    /**
     * A client that renews the sync lock and reports every request before and after it is sent.
     */
    public function client(string $token, Closure $checkLock, ?Closure $progress): PendingRequest
    {
        $started = microtime(true);

        return Http::baseUrl('https://api.github.com')
            ->withToken($token)
            ->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->connectTimeout(5)
            ->timeout(15)
            ->beforeSending(function (Request $request) use ($checkLock, $progress, &$started): void {
                $checkLock();
                $started = microtime(true);
                $progress?->__invoke('request', ['message' => $request->method().' '.parse_url($request->url(), PHP_URL_PATH)]);
            })
            ->afterResponse(function (Response $response) use ($checkLock, $progress, &$started): ?Response {
                $progress?->__invoke('request', ['message' => 'HTTP '.$response->status().' · '.round((microtime(true) - $started) * 1000).' ms']);
                $checkLock();

                return null;
            });
    }

    /**
     * @throws RequestException
     */
    public function headCommitSha(PendingRequest $client, string $repository, string $branch): string
    {
        $sha = $client->get("/repos/{$repository}/git/ref/heads/".implode('/', array_map(rawurlencode(...), explode('/', $branch))))
            ->throw()->json('object.sha');

        if (! is_string($sha) || $sha === '') {
            throw new ZennPushException('GitHub did not return the branch head.');
        }

        return $sha;
    }

    /**
     * Write every file in one commit through the Git Data API. The branch ref is moved
     * without force, so GitHub rejects the update if anyone pushed since the head was read.
     *
     * @param  array<string, string>  $texts  Repository path => UTF-8 text.
     * @param  array<string, string>  $binaries  Repository path => raw bytes.
     * @param  list<string>  $deletes  Repository paths removed in the same commit.
     *
     * @throws RequestException
     */
    public function commit(PendingRequest $client, string $repository, string $branch, string $headSha, Closure $checkLock, string $message, array $texts, array $binaries, array $deletes = []): void
    {
        $baseTree = $client->get("/repos/{$repository}/git/commits/{$headSha}")->throw()->json('tree.sha');
        if (! is_string($baseTree) || $baseTree === '') {
            throw new ZennPushException('GitHub did not return the branch tree.');
        }

        $entries = [];
        foreach ($binaries as $path => $bytes) {
            $checkLock();
            $blobSha = $client->post("/repos/{$repository}/git/blobs", ['content' => base64_encode($bytes), 'encoding' => 'base64'])
                ->throw()->json('sha');
            if (! is_string($blobSha) || $blobSha === '') {
                throw new ZennPushException('GitHub did not return a blob SHA.');
            }
            $entries[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $blobSha];
        }
        foreach ($texts as $path => $text) {
            $entries[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'content' => $text];
        }

        foreach ($deletes as $path) {
            $entries[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }

        $treeSha = $client->post("/repos/{$repository}/git/trees", ['base_tree' => $baseTree, 'tree' => $entries])->throw()->json('sha');
        $commitSha = is_string($treeSha) && $treeSha !== ''
            ? $client->post("/repos/{$repository}/git/commits", ['message' => $message, 'tree' => $treeSha, 'parents' => [$headSha]])->throw()->json('sha')
            : null;
        if (! is_string($commitSha) || $commitSha === '') {
            throw new ZennPushException('GitHub did not create the commit.');
        }

        $checkLock();
        $client->patch("/repos/{$repository}/git/refs/heads/".implode('/', array_map(rawurlencode(...), explode('/', $branch))), ['sha' => $commitSha, 'force' => false])->throw();
    }

    /**
     * @throws RequestException
     */
    public function remoteSha(PendingRequest $client, string $repository, string $ref, string $path): ?string
    {
        $response = $client->get("/repos/{$repository}/contents/{$path}", ['ref' => $ref]);

        if ($response->notFound()) {
            return null;
        }

        $sha = $response->throw()->json('sha');

        if (! is_string($sha) || $sha === '') {
            throw new ZennPushException('GitHub did not return a file SHA.');
        }

        return $sha;
    }

    public function blobSha(string $content): string
    {
        return sha1('blob '.strlen($content)."\0".$content);
    }

    /**
     * The files directly inside a repository directory, read from a pinned commit.
     *
     * @return array<string, string> Repository path => blob SHA; empty when the directory does not exist.
     *
     * @throws RequestException
     */
    public function directoryShas(PendingRequest $client, string $repository, string $ref, string $directory): array
    {
        $response = $client->get("/repos/{$repository}/contents/".implode('/', array_map(rawurlencode(...), explode('/', $directory))), ['ref' => $ref]);

        if ($response->notFound()) {
            return [];
        }

        $entries = $response->throw()->json();
        if (! is_array($entries) || ! array_is_list($entries)) {
            throw new ZennPushException('GitHub did not return a directory listing.');
        }

        $shas = [];
        foreach ($entries as $entry) {
            if (($entry['type'] ?? null) === 'file' && is_string($entry['path'] ?? null) && is_string($entry['sha'] ?? null)) {
                $shas[$entry['path']] = $entry['sha'];
            }
        }

        return $shas;
    }
}
