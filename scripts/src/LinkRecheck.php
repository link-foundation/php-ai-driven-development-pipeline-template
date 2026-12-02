<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Pipeline;

/**
 * Re-checks transport failures and transient HTTP responses (issues #12, #18).
 *
 * lychee's `--max-retries` cannot retry a connection reset during connect
 * (lycheeverse/lychee#2297: the error is classified by its phase, and the
 * connect phase is answered `false`), so a healthy URL that answers a RST --
 * a normal event for a rate-limiting or load-shedding host seen from a CI
 * address range -- is reported as broken without a single retry. This class
 * asks those URLs again, outside lychee, with a round-robin doubling wait
 * inside a wall-clock budget.
 *
 * A 429 or 5xx asks for a later retry. Other rejected HTTP statuses stay
 * final, and a transient response must recover to an accepted status.
 */
final class LinkRecheck
{
    public const ACCEPT_DEFAULT = '100..=103,200..=299';
    public const USER_AGENT_DEFAULT = 'lychee';

    /** @var callable(string, string, float): int */
    private $fetch;

    /** @var callable(): float */
    private $clock;

    /** @var callable(float): void */
    private $sleep;

    /**
     * @param (callable(string, string, float): int)|null $fetch GETs one URL and
     *                                             returns its final status;
     *                                             throws when no host
     *                                             answered. Injectable so
     *                                             tests run without network.
     * @param (callable(): float)|null $clock Monotonic time in seconds.
     * @param (callable(float): void)|null $sleep Wait in milliseconds.
     */
    public function __construct(?callable $fetch = null, ?callable $clock = null, ?callable $sleep = null)
    {
        $this->fetch = $fetch ?? self::defaultFetch();
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->sleep = $sleep ?? static function (float $ms): void {
            usleep((int) ($ms * 1000));
        };
    }

    public static function isTransientStatus(int $status): bool
    {
        return $status === 429 || ($status >= 500 && $status <= 599);
    }

    /**
     * Split the report into failures, recording whether a host answered.
     *
     * A failure is "answered" when a numeric status marker is present ([404])
     * or the detail says "Rejected status code" -- a host answered, and the
     * status can then be classified as transient or permanent. Everything
     * else ([ERROR], [TIMEOUT], [UNKNOWN]) is a
     * failure where no host ever answered.
     *
     * @return list<LycheeFailure>
     */
    public static function parseLycheeFailures(string $content): array
    {
        return LycheeFailure::fromReport($content);
    }

    /**
     * Build an "is this status accepted" predicate from a lychee --accept
     * list.
     *
     * Accepts the lychee syntax `100..=103,200..=299,429` with stray spaces.
     *
     * @return callable(int): bool
     */
    public static function parseAcceptRanges(string $spec): callable
    {
        $accepted = [];

        foreach (explode(',', $spec) as $part) {
            $trimmed = trim($part);

            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^(\d+)\.\.=(\d+)$/', $trimmed, $range) === 1) {
                for ($status = (int) $range[1]; $status <= (int) $range[2]; ++$status) {
                    $accepted[$status] = true;
                }
            } elseif (preg_match('/^\d{3}$/', $trimmed) === 1) {
                $accepted[(int) $trimmed] = true;
            }
        }

        return static fn (int $status): bool => isset($accepted[$status]);
    }

    /**
     * Extract the --accept list and --user-agent the lychee step runs with.
     *
     * The re-check must judge a URL by the same rules the checker used, so a
     * link lychee would have accepted is accepted here too. When the workflow
     * does not set the flags, lychee's documented defaults are returned.
     *
     * @return array{string, string}
     */
    public static function extractLycheeRequestOptions(string $workflowText): array
    {
        preg_match('/--accept[=\s]+"?([^\s"\']+)"?/', $workflowText, $accept);
        preg_match('/--user-agent[=\s]+"?([^\s"\']+)"?/', $workflowText, $userAgent);

        return [
            $accept[1] ?? self::ACCEPT_DEFAULT,
            $userAgent[1] ?? self::USER_AGENT_DEFAULT,
        ];
    }

    /**
     * Partition already-extracted broken URLs into the ones still to look up
     * and the ones the re-check found healthy.
     *
     * A URL that never answered lychee but answers the re-check is not a
     * broken link; keeping it in the archive report would send a healthy URL
     * to the Wayback Machine and fail the job on it.
     *
     * @param list<string> $urls
     * @return array{remaining: list<string>, recovered: list<string>}
     */
    public static function splitRecoveredUrls(array $urls, string $recoveredText): array
    {
        $recoveredSet = [];

        foreach (explode("\n", $recoveredText) as $line) {
            $trimmed = trim($line);

            if ($trimmed !== '') {
                $recoveredSet[$trimmed] = true;
            }
        }

        $remaining = [];
        $recovered = [];

        foreach ($urls as $url) {
            if (isset($recoveredSet[$url])) {
                $recovered[] = $url;
            } else {
                $remaining[] = $url;
            }
        }

        return ['remaining' => $remaining, 'recovered' => $recovered];
    }

    /**
     * Ask every URL once more, round-robin with a doubling wait.
     *
     * Runs until everything either answers accepted or the budget runs out.
     * Accepted answers recover a URL. Transport errors, 429 and 5xx are
     * retried with exponential backoff, up to eight rounds inside the budget.
     * Other rejected statuses fail permanently, including a genuine 404.
     *
     * @param list<string> $urls
     * @return array{recovered: list<string>, still_broken: list<array{url: string, status: int|null, reason: string}>}
     */
    public function recheckUnanswered(
        array $urls,
        string $accept,
        string $userAgent,
        float $budgetSeconds = 240.0,
        float $initialWaitMs = 2000.0,
    ): array {
        $isAccepted = self::parseAcceptRanges($accept);
        $deadline = ($this->clock)() + max(0.0, $budgetSeconds);
        $waitMs = max(0.0, $initialWaitMs);

        $recovered = [];
        $rejected = [];
        $pending = [];
        foreach (array_unique($urls) as $url) {
            if (str_contains($url, '#')) {
                $rejected[] = ['url' => $url, 'status' => null, 'reason' => 'fragment must be checked by lychee'];
            } else {
                $pending[] = $url;
            }
        }
        $lastStatuses = [];

        for ($round = 0; $round < 8 && $pending !== [] && ($this->clock)() < $deadline; ++$round) {
            if ($round > 0) {
                if (($this->clock)() + $waitMs / 1000 >= $deadline) {
                    break;
                }

                ($this->sleep)($waitMs);
                $waitMs *= 2;
            }

            $stillPending = [];

            foreach ($pending as $url) {
                $remaining = $deadline - ($this->clock)();
                if ($remaining <= 0) {
                    $stillPending[] = $url;

                    continue;
                }

                try {
                    $status = ($this->fetch)($url, $userAgent, min(30.0, $remaining));
                } catch (\Throwable) {
                    // No answer this round, whatever the cause.
                    $stillPending[] = $url;

                    continue;
                }

                if ($isAccepted($status)) {
                    $recovered[] = $url;
                } elseif (self::isTransientStatus($status)) {
                    $lastStatuses[$url] = $status;
                    $stillPending[] = $url;
                } else {
                    $rejected[] = [
                        'url' => $url,
                        'status' => $status,
                        'reason' => "answered {$status}, which lychee does not accept",
                    ];
                }
            }

            $pending = $stillPending;
        }

        foreach ($pending as $url) {
            $rejected[] = [
                'url' => $url,
                'status' => $lastStatuses[$url] ?? null,
                'reason' => 'no accepted answer within the re-check budget or retry limit',
            ];
        }

        return ['recovered' => $recovered, 'still_broken' => $rejected];
    }

    /**
     * @return callable(string, string, float): int
     */
    private static function defaultFetch(): callable
    {
        return static function (string $url, string $userAgent, float $timeout): int {
            $request = curl_init($url);
            $status = 0;
            $hasLocation = false;
            $complete = false;

            curl_setopt_array($request, [
                CURLOPT_HTTPGET => true,
                CURLOPT_USERAGENT => $userAgent !== '' ? $userAgent : self::USER_AGENT_DEFAULT,
                CURLOPT_TIMEOUT_MS => max(1, (int) ($timeout * 1000)),
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_PROTOCOLS_STR => 'http,https',
                CURLOPT_REDIR_PROTOCOLS_STR => 'http,https',
                CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
                CURLOPT_HEADERFUNCTION => static function (
                    \CurlHandle $handle,
                    string $line,
                ) use (&$status, &$hasLocation, &$complete): int {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                        $status = (int) $match[1];
                        $hasLocation = false;
                    } elseif (stripos($line, 'Location:') === 0) {
                        $hasLocation = trim(substr($line, 9)) !== '';
                    } elseif ($line === "\r\n" || $line === "\n") {
                        $informational = $status >= 100 && $status < 200 && $status !== 101;
                        $redirect = $status >= 300 && $status < 400 && $hasLocation;
                        if ($status > 0 && !$informational && !$redirect) {
                            // Stop after the final response headers. A short
                            // callback return stops cURL before the body.
                            $complete = true;

                            return 0;
                        }
                    }

                    return \strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static fn (\CurlHandle $handle, string $body): int => \strlen($body),
            ]);

            $result = curl_exec($request);
            if (!$complete && ($result === false || $status === 0)) {
                throw new \RuntimeException("no answer from {$url}");
            }

            return $status;
        };
    }
}
