<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Pipeline;

/**
 * Thin wrapper over the `gh` CLI for GitHub Release operations. The CLI handles
 * authentication via GH_TOKEN / GITHUB_TOKEN, so no token plumbing is needed
 * here.
 */
final class GitHub
{
    public function __construct(private readonly string $repository)
    {
    }

    public static function fromEnv(?string $repository = null): self
    {
        $repo = $repository ?? getenv('GITHUB_REPOSITORY') ?: '';

        return new self($repo);
    }

    public function repository(): string
    {
        return $this->repository;
    }

    /** Only a confirmed 404 or a different publication state permits recovery. */
    public function releaseExists(string $tag, bool $prerelease = false): bool
    {
        // gh release view also searches drafts and can collapse API errors
        // into "release not found". Query the published tag directly.
        $result = Process::run([
            'gh', 'api', "repos/{$this->repository}/releases/tags/" . rawurlencode($tag),
        ]);

        if (!$result->ok()) {
            if (preg_match('/\bHTTP 404\b/', $result->stderr) === 1) {
                return false;
            }

            throw new \RuntimeException("GitHub release lookup failed for {$tag}: " . trim($result->stderr));
        }

        $page = json_decode($result->stdout);
        if (!\is_string($page->tag_name ?? null)
            || !\is_bool($page->draft ?? null)
            || !\is_bool($page->prerelease ?? null)) {
            throw new \RuntimeException("Invalid GitHub release metadata for {$tag}.");
        }

        return $page->tag_name === $tag && !$page->draft && $page->prerelease === $prerelease;
    }

    public function createRelease(string $tag, string $title, string $notesFile, bool $prerelease = false): bool
    {
        $command = [
            'gh', 'release', 'create', $tag,
            '--repo', $this->repository,
            '--title', $title,
            '--notes-file', $notesFile,
        ];

        if ($prerelease) {
            $command[] = '--prerelease';
        }

        $result = Process::run($command);

        if ($result->ok()) {
            return true;
        }

        if (str_contains($result->stderr, 'already exists') || str_contains($result->stderr, 'already_exists')) {
            try {
                if ($this->releaseExists($tag, $prerelease)) {
                    Actions::notice("Verified existing release {$tag}.");

                    return true;
                }
            } catch (\RuntimeException $error) {
                Actions::error($error->getMessage());

                return false;
            }

            Actions::error("No matching published release for {$tag}. Check the existing page before retrying.");

            return false;
        }

        Actions::error('Failed to create release: ' . $result->stderr);

        return false;
    }
}
