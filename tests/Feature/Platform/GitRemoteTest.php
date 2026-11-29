<?php

/*
 * The default branch of a public repository from the Git protocol (smart HTTP), which hosts do
 * not limit like their APIs.
 */

use App\Services\Platform\GitRemote;
use Illuminate\Support\Facades\Http;

it('reads the default branch from the reference advertisement', function (string $url, string $requested) {
    Http::preventStrayRequests();
    Http::fake([$requested => Http::response("001e# service=git-upload-pack\n0000"
        .'00a1'.str_repeat('b', 40)." HEAD\0multi_ack side-band-64k symref=HEAD:refs/heads/develop/v2 agent=git/2.47\n0000")]);

    expect(GitRemote::defaultBranch($url))->toBe('develop/v2');
})->with([
    'GitHub without .git' => ['https://github.com/owner/app', 'https://github.com/owner/app.git/info/refs*'],
    'with .git and a slash' => ['https://git.example.com/owner/app.git/', 'https://git.example.com/owner/app.git/info/refs*'],
]);

it('tells nothing when the repository does not answer, answers without HEAD, or is not over HTTP', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://github.com/owner/private.git/*' => Http::response('Authentication required', 401),
        'https://github.com/owner/empty.git/*' => Http::response("001e# service=git-upload-pack\n00000000"),
    ]);

    expect(GitRemote::defaultBranch('https://github.com/owner/private'))->toBeNull()
        ->and(GitRemote::defaultBranch('https://github.com/owner/empty'))->toBeNull()
        ->and(GitRemote::defaultBranch('git@github.com:owner/app.git'))->toBeNull();
});
