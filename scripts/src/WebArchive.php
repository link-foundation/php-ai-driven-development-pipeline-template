<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Pipeline;

/**
 * Checks broken links against the Internet Archive's Wayback Machine.
 *
 * When lychee reports a broken link we do not fail immediately: a permanent
 * snapshot on archive.org is a suggested replacement. This mirrors the
 * JavaScript template's web-archive fallback, rewritten as native PHP.
 */
final class WebArchive
{
    public const AVAILABILITY_API = 'https://archive.org/wayback/available';

    /** Number of times to query the availability API before giving up. */
    public const MAX_ATTEMPTS = 3;

    /** @var callable(int): void */
    private $sleeper;

    /**
     * @param (callable(int): void)|null $sleeper backoff hook (defaults to sleep);
     *                                             injectable so tests run instantly
     */
    public function __construct(
        private readonly Http $http = new Http(),
        ?callable $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** @return list<string> */
    public static function extractUrls(string $report): array
    {
        $urls = [];

        foreach (LycheeFailure::fromReport($report) as $failure) {
            $url = $failure->url;
            if (preg_match('#^https?://#i', $url) !== 1) {
                continue;
            }

            // Ignore the archive itself to avoid recursive suggestions.
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($host === 'web.archive.org' || ($host === 'archive.org' && str_starts_with($path, '/wayback'))) {
                continue;
            }

            $urls[$url] = true;
        }

        return array_keys($urls);
    }

    /**
     * Retry empty responses as well as unavailable or invalid ones. An
     * apparent empty snapshot set can be temporary. If every attempt fails to
     * give a valid answer, archive availability stays unknown.
     *
     * @return array{status: 'archived', url: string}|array{status: 'missing'|'unknown'}
     */
    public function snapshot(string $url): array
    {
        $endpoint = self::AVAILABILITY_API . '?url=' . rawurlencode($url);
        $hasEmptyResult = false;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; ++$attempt) {
            $response = $this->http->get($endpoint);

            if ($response['status'] === 200) {
                $data = json_decode($response['body']);
                $snapshots = $data instanceof \stdClass ? ($data->archived_snapshots ?? null) : null;
                if ($snapshots === [] || ($snapshots instanceof \stdClass && get_object_vars($snapshots) === [])) {
                    $hasEmptyResult = true;
                } elseif ($snapshots instanceof \stdClass) {
                    $closest = $snapshots->closest ?? null;
                    if ($closest instanceof \stdClass && ($closest->available ?? null) === true) {
                        $snapshotUrl = $closest->url ?? null;
                        if (
                            \is_string($snapshotUrl) && preg_match('#^https?://#i', $snapshotUrl) === 1
                            && filter_var($snapshotUrl, FILTER_VALIDATE_URL) !== false
                        ) {
                            return ['status' => 'archived', 'url' => $snapshotUrl];
                        }
                    }
                }
            }

            if ($attempt < self::MAX_ATTEMPTS) {
                ($this->sleeper)($attempt);
            }
        }

        return ['status' => $hasEmptyResult ? 'missing' : 'unknown'];
    }

    /**
     * @param list<string> $urls
     * @return array{archived: array<string, string>, missing: list<string>, unknown: list<string>}
     */
    public function review(array $urls): array
    {
        $result = ['archived' => [], 'missing' => [], 'unknown' => []];

        foreach ($urls as $url) {
            $snapshot = $this->snapshot($url);

            if ($snapshot['status'] === 'archived') {
                $result['archived'][$url] = $snapshot['url'];
            } else {
                $result[$snapshot['status']][] = $url;
            }
        }

        return $result;
    }
}
