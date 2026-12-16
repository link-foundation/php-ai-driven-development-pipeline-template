<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Pipeline;

/**
 * Queries the Packagist registry — the source of truth for "is this version
 * published?". We never trust git tags for that decision, because a tag can be
 * pushed while Packagist has not yet imported the release (mirroring the
 * registry-is-truth lesson from the sibling templates).
 */
final class Packagist
{
    public const DEFAULT_BASE_URL = 'https://repo.packagist.org';

    public function __construct(
        private readonly Http $http = new Http(),
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
    ) {
    }

    public function metadataUrl(string $packageName): string
    {
        return rtrim($this->baseUrl, '/') . '/p2/' . strtolower($packageName) . '.json';
    }

    /**
     * Return every published version for a package (lowercased "x.y.z", without
     * a leading "v"). Returns an empty array when the package is unknown (404).
     *
     * @return list<string>
     */
    public function publishedVersions(string $packageName): array
    {
        $deadline = time() + 100;
        for ($attempt = 1; ; ++$attempt) {
            $response = $this->http->get($this->metadataUrl($packageName));
            $status = $response['status'];
            if ($status === 404) {
                return [];
            }
            if ($status === 200) {
                break;
            }
            $transient = $status === 0 || $status === 429 || ($status >= 500 && $status < 600);
            if (!$transient || $attempt >= 3 || time() + $attempt + 30 > $deadline) {
                throw new \RuntimeException("Packagist lookup failed for {$packageName} (HTTP {$status}, attempt {$attempt}).");
            }
            sleep($attempt);
        }

        $data = json_decode($response['body']);
        $name = strtolower($packageName);
        $releases = $data->packages->{$name} ?? null;
        if (!\is_array($releases)) {
            throw new \RuntimeException("Invalid Packagist metadata for {$packageName}.");
        }

        $versions = [];
        foreach ($releases as $release) {
            $version = $release->version ?? null;
            if (!\is_string($version) || trim(ltrim($version, 'vV')) === ''
                || (property_exists($release, 'name') && $release->name !== $name)) {
                throw new \RuntimeException("Invalid Packagist release for {$packageName}.");
            }
            $versions[] = strtolower(ltrim($version, 'vV'));
        }

        return $versions;
    }

    public function awaitVersion(string $package, string $version, int $timeout, int $interval): void
    {
        $deadline = time() + $timeout;
        do {
            if ($this->hasVersion($package, $version)) {
                return;
            }
            $remaining = $deadline - time();
            if ($remaining <= 0) {
                break;
            }
            sleep(min($interval, $remaining));
        } while (time() < $deadline);

        throw new \RuntimeException("Packagist did not import {$package} {$version} within {$timeout}s. "
            . "Check the Packagist webhook and retry the same tag v{$version}.");
    }

    public function hasVersion(string $packageName, string $version): bool
    {
        $needle = strtolower(ltrim($version, 'vV'));

        return \in_array($needle, $this->publishedVersions($packageName), true);
    }
}
