<?php

namespace App\Support\Docs;

/**
 * P-88 / ADR 0030: addresses in the repository for what the Розробка screen shows. It only
 * composes strings from `config('development.repo_url')` (a ready HTTPS address) and
 * `development.repo_branch`: no network, no check that a commit or file exists, no guessing.
 * Without a usable address every method returns null and the view keeps plain text.
 */
final class RepoLinks
{
    /** `…/commit/<hash>`; null without an address or when the value is not a hash. */
    public static function commit(string $hash): ?string
    {
        $base = self::base();

        return $base !== null && preg_match('/^[0-9a-f]{4,40}$/i', $hash) ? $base.'/commit/'.$hash : null;
    }

    /** `…/blob/<branch>/<path>`; null without an address or for a path outside the repository. */
    public static function file(?string $path): ?string
    {
        $base = self::base();
        $branch = trim((string) config('development.repo_branch'), '/');
        if ($base === null || $branch === '' || $path === null || $path === '' || str_starts_with($path, '/') || str_contains($path, '..')) {
            return null;
        }

        return $base.'/blob/'.implode('/', array_map('rawurlencode', explode('/', $branch))).'/'.implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** Only an http(s) address counts; an SSH remote or any other value is treated as unset. */
    private static function base(): ?string
    {
        $url = rtrim(trim((string) config('development.repo_url')), '/');

        return preg_match('#^https?://[^\s"\'<>]+$#i', $url) ? $url : null;
    }
}
