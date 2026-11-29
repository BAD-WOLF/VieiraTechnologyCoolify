<?php

namespace App\Services\Platform;

use Illuminate\Support\Facades\Http;

/**
 * What a public Git repository says about itself over the Git protocol (smart HTTP), without
 * the API of its host: GitHub limits its API for clients without a token, the Git protocol not.
 */
final class GitRemote
{
    /** The default branch of a public repository (HEAD), or null when it cannot be told. */
    public static function defaultBranch(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        if (! preg_match('#^https?://#i', $url)) {
            return null;
        }
        if (! str_ends_with($url, '.git')) {
            $url .= '.git';
        }
        try {
            $response = Http::timeout(15)->withHeaders(['User-Agent' => 'git/2.47.0'])->get("{$url}/info/refs", ['service' => 'git-upload-pack']);
        } catch (\Throwable) {
            return null;
        }
        // The first reference line carries the capabilities, among them symref=HEAD:refs/heads/<branch>.
        if (! $response->successful() || ! preg_match('#symref=HEAD:refs/heads/([^\s\x00]+)#', $response->body(), $match)) {
            return null;
        }

        return $match[1];
    }
}
