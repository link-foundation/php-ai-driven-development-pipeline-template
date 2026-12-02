<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Tests\Pipeline;

use LinkFoundation\Template\Pipeline\Http;
use LinkFoundation\Template\Pipeline\WebArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebArchiveTest extends TestCase
{
    /** No-op backoff so retry paths don't actually sleep during tests. */
    private static function noSleep(): callable
    {
        return static function (int $seconds): void {
        };
    }

    public function testExtractsBrokenLinkUrlsFromErrorEntries(): void
    {
        $report = <<<MD
            ## Errors per input

            ### Errors in docs/BEST-PRACTICES.md

            * [404] <https://example.com/missing> | Rejected status code: 404 Not Found
            * [ERROR] <https://example.org/page> | Network error: Connection reset by peer
            MD;

        $urls = WebArchive::extractUrls($report);

        self::assertContains('https://example.com/missing', $urls);
        self::assertContains('https://example.org/page', $urls);
    }

    public function testSkipsArchiveLinks(): void
    {
        $report = <<<MD
            * [404] <https://example.com/missing> | Rejected status code: 404 Not Found
            * [404] <https://web.archive.org/web/2020/https://example.com/missing> | Rejected status code: 404
            MD;

        $urls = WebArchive::extractUrls($report);

        self::assertContains('https://example.com/missing', $urls);
        self::assertNotContains('https://web.archive.org/web/2020/https://example.com/missing', $urls);
    }

    /**
     * Regression: lychee-action appends a `[Full Github Actions output](…)`
     * footer (the action run URL with `?check_suite_focus=true`) to the Markdown
     * report. It is not a broken link and has no Web Archive snapshot, so picking
     * it up used to fail the job even when every real broken link was archived.
     */
    public function testIgnoresActionFooterAndSummaryTable(): void
    {
        $report = <<<MD
            # Summary

            | Status         | Count |
            |----------------|-------|
            | 🔍 Total       | 53    |
            | 🚫 Errors      | 1     |

            ## Errors per input

            ### Errors in docs/BEST-PRACTICES.md

            * [ERROR] <https://www.php-fig.org/psr/psr-12/> | Network error: Connection reset by peer

            [Full Github Actions output](https://github.com/link-foundation/php-ai-driven-development-pipeline-template/actions/runs/27229118794?check_suite_focus=true)
            MD;

        $urls = WebArchive::extractUrls($report);

        self::assertSame(['https://www.php-fig.org/psr/psr-12/'], $urls);
    }

    public function testPreservesAutolinksAndScopesLookupsToErrorsAndTimeouts(): void
    {
        $report = <<<MD
            * [404] <https://example.com/before-errors>
            ## Errors per input
            ### Errors in README.md
            * [404]<https://example.com/docs.> | Rejected status code: 404
            * [404] <https://example.com/path(part)> (at 4:2) | Rejected status code: 404
            ## Timeouts per input
            * [TIMEOUT] <https://example.com/run?q=%2f#part!> | Timeout
            * [TIMEOUT] <https://example.com/docs.> | Timeout
            ## Redirects per input
            * https://example.com/old --[301]--> https://example.com/new
            ## Ignored per input
            * [IGNORED] <https://example.com/ignored>
            MD;
        $expected = [
            'https://example.com/docs.',
            'https://example.com/path(part)',
            'https://example.com/run?q=%2f#part!',
        ];
        $urls = WebArchive::extractUrls(str_replace("\n", "\r\n", $report));
        self::assertSame($expected, $urls);

        $queries = [];
        $archive = new WebArchive(new Http(static function (string $method, string $endpoint) use (&$queries): array {
            $queries[] = $endpoint;

            return ['status' => 200, 'body' => '{"archived_snapshots":{"closest":{"available":true,"url":"https://web.archive.org/web/example"}}}'];
        }), self::noSleep());
        $archive->review($urls);
        self::assertSame(
            array_map(static fn (string $url): string => WebArchive::AVAILABILITY_API . '?url=' . rawurlencode($url), $expected),
            $queries,
        );
    }

    public function testLegacyBareUrlsRetainPunctuationTrimming(): void
    {
        self::assertSame(
            ['https://example.com/page'],
            WebArchive::extractUrls('* [404] https://example.com/page. | Missing'),
        );
    }

    public function testSnapshotReturnsUrlWhenAvailable(): void
    {
        $json = json_encode([
            'archived_snapshots' => [
                'closest' => ['available' => true, 'url' => 'http://web.archive.org/web/x'],
            ],
        ]);
        self::assertIsString($json);

        $archive = new WebArchive(new Http(static fn (): array => ['status' => 200, 'body' => $json]));

        self::assertSame(['status' => 'archived', 'url' => 'http://web.archive.org/web/x'], $archive->snapshot('https://example.com'));
    }

    public function testSnapshotReportsMissingForAValidEmptyObject(): void
    {
        $archive = new WebArchive(new Http(static fn (): array => [
            'status' => 200,
            'body' => '{"archived_snapshots":{}}',
        ]), self::noSleep());

        self::assertSame(['status' => 'missing'], $archive->snapshot('https://example.com'));
    }

    public function testSnapshotRetriesWhenApiIsRateLimited(): void
    {
        // The availability API answers HTTP 200 with an empty snapshot set when
        // rate-limited; the second attempt succeeds.
        $empty = json_encode(['archived_snapshots' => []]) ?: '';
        $found = json_encode([
            'archived_snapshots' => ['closest' => ['available' => true, 'url' => 'http://web.archive.org/web/ok']],
        ]) ?: '';

        $calls = 0;
        $http = new Http(static function () use (&$calls, $empty, $found): array {
            ++$calls;

            return ['status' => 200, 'body' => $calls === 1 ? $empty : $found];
        });

        $archive = new WebArchive($http, self::noSleep());

        self::assertSame(['status' => 'archived', 'url' => 'http://web.archive.org/web/ok'], $archive->snapshot('https://example.com'));
        self::assertSame(2, $calls, 'should retry after the first inconclusive answer');
    }

    public function testSnapshotGivesUpAfterMaxAttempts(): void
    {
        $calls = 0;
        $http = new Http(static function () use (&$calls): array {
            ++$calls;

            return ['status' => 200, 'body' => json_encode(['archived_snapshots' => []]) ?: ''];
        });

        $archive = new WebArchive($http, self::noSleep());

        self::assertSame(['status' => 'missing'], $archive->snapshot('https://example.com'));
        self::assertSame(WebArchive::MAX_ATTEMPTS, $calls);
    }

    #[DataProvider('unavailableResponses')]
    public function testUnavailableOrInvalidResponsesStayUnknown(int $status, string $body): void
    {
        $calls = 0;
        $waits = [];
        $archive = new WebArchive(new Http(static function () use (&$calls, $status, $body): array {
            ++$calls;

            return ['status' => $status, 'body' => $body];
        }), static function (int $seconds) use (&$waits): void {
            $waits[] = $seconds;
        });

        self::assertSame(
            ['archived' => [], 'missing' => [], 'unknown' => ['https://example.com/deleted']],
            $archive->review(['https://example.com/deleted']),
        );
        self::assertSame(WebArchive::MAX_ATTEMPTS, $calls);
        self::assertSame([1, 2], $waits);
    }

    /** @return iterable<string, array{int, string}> */
    public static function unavailableResponses(): iterable
    {
        yield 'service unavailable' => [503, 'Service unavailable'];
        yield 'transport failure' => [0, ''];
        yield 'invalid JSON' => [200, '<html>'];
        yield 'missing collection' => [200, '{}'];
        yield 'invalid closest result' => [200, '{"archived_snapshots":{"closest":{"available":true,"url":5}}}'];
        yield 'malformed snapshot URL' => [
            200,
            '{"archived_snapshots":{"closest":{"available":true,"url":"https://?"}}}',
        ];
    }

    public function testSnapshotRecoversAfterAnInitial503(): void
    {
        $calls = 0;
        $archive = new WebArchive(new Http(static function () use (&$calls): array {
            return ++$calls === 1
                ? ['status' => 503, 'body' => 'Service unavailable']
                : ['status' => 200, 'body' => '{"archived_snapshots":{"closest":{"available":true,"url":"https://web.archive.org/web/example"}}}'];
        }), self::noSleep());

        self::assertSame(
            ['status' => 'archived', 'url' => 'https://web.archive.org/web/example'],
            $archive->snapshot('https://example.com'),
        );
        self::assertSame(2, $calls);
    }

    public function testReviewPartitionsArchivedMissingAndUnknown(): void
    {
        $responses = [
            'https://archived.test' => ['status' => 200, 'body' => json_encode([
                'archived_snapshots' => ['closest' => ['available' => true, 'url' => 'http://snap']],
            ]) ?: ''],
            'https://missing.test' => ['status' => 200, 'body' => json_encode([
                'archived_snapshots' => [],
            ]) ?: ''],
        ];

        $http = new Http(static function (string $method, string $url) use ($responses): array {
            foreach ($responses as $needle => $response) {
                if (str_contains($url, rawurlencode($needle))) {
                    return $response;
                }
            }

            return ['status' => 404, 'body' => ''];
        });

        $result = new WebArchive($http, self::noSleep())->review(['https://archived.test', 'https://missing.test', 'https://unknown.test']);

        self::assertArrayHasKey('https://archived.test', $result['archived']);
        self::assertSame(['https://missing.test'], $result['missing']);
        self::assertSame(['https://unknown.test'], $result['unknown']);
    }
}
