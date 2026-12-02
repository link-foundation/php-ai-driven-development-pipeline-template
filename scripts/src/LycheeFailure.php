<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Pipeline;

/**
 * One failure entry from the lychee markdown report.
 *
 * `answered` distinguishes HTTP responses from transport errors. A 429 or
 * 5xx response is transient; other answered failures remain final.
 */
final class LycheeFailure
{
    public function __construct(
        public readonly string $marker,
        public readonly string $url,
        public readonly string $detail,
        public readonly bool $answered,
    ) {
    }

    /** @return list<self> */
    public static function fromReport(string $report): array
    {
        // Older reports can omit per-input sections entirely.
        $content = $report;
        if (preg_match('/^##[ \t]+[^\r\n]+ per input[ \t]*\r?$/m', $report) === 1) {
            $sections = preg_split('/^#{1,2}[ \t]+([^\r\n]+?)[ \t]*\r?$/m', $report, -1, PREG_SPLIT_DELIM_CAPTURE);
            if ($sections === false) {
                return [];
            }

            $content = '';
            for ($index = 1; $index < \count($sections); $index += 2) {
                if (\in_array($sections[$index], ['Errors per input', 'Timeouts per input'], true)) {
                    $content .= $sections[$index + 1];
                }
            }
        }

        preg_match_all(
            '#^[ \t]*[*-][ \t]*\[([^\]\r\n]+)\][ \t]*(?:<([^>\r\n]+)>|([^<\s>|)]+))'
            . '(?:[ \t]+\(at [^\)\r\n]*\))?[ \t]*\|?[ \t]*(.*)$#m',
            $content,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );

        $failures = [];
        foreach ($matches as [, $marker, $autolink, $bare, $detail]) {
            $marker = trim($marker);
            $url = $autolink ?? rtrim($bare ?? '', '.,;!?');
            if ($url === '') {
                continue;
            }

            $failures[] = new self(
                $marker,
                $url,
                trim($detail),
                preg_match('/^\d{3}$/', $marker) === 1 || stripos($detail, 'rejected status code') !== false,
            );
        }

        return $failures;
    }

    public function shouldRetry(): bool
    {
        if (preg_match('#^https?://#i', $this->url) !== 1) {
            return false;
        }

        if (!$this->answered) {
            return true;
        }

        $status = (int) $this->marker;
        if (preg_match('/rejected status code:\s*(\d{3})/i', $this->detail, $match) === 1) {
            $status = (int) $match[1];
        }

        return LinkRecheck::isTransientStatus($status);
    }
}
