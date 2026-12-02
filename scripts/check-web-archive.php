<?php

declare(strict_types=1);

/**
 * Read a lychee broken-link report and check each URL against the Wayback
 * Machine. Sets the `all_archived` step output to true only when every broken
 * link has a verified archived snapshot.
 *
 * URLs the link re-check (scripts/recheck-broken-links.php) found healthy are
 * dropped from the archive lookup: a URL that never answered lychee but
 * answers the re-check is not a broken link, and keeping it in this report
 * would send a healthy URL to the Wayback Machine and fail the job on it.
 *
 * Input: LYCHEE_OUTPUT env var (path to the lychee markdown report) and
 * RECOVERED_URLS env var (path to the re-check's recovered list, when the
 * re-check step ran).
 */

require_once __DIR__ . '/bootstrap.php';

use LinkFoundation\Template\Pipeline\Actions;
use LinkFoundation\Template\Pipeline\LinkRecheck;
use LinkFoundation\Template\Pipeline\WebArchive;

$reportPath = getenv('LYCHEE_OUTPUT') ?: 'lychee/out.md';

if (!is_file($reportPath)) {
    Actions::warning("Lychee report not found at {$reportPath}; cannot check the Web Archive.");
    Actions::setBoolOutput('all_archived', false);
    exit(0);
}

$report = file_get_contents($reportPath) ?: '';
$urls = WebArchive::extractUrls($report);

$recoveredPath = getenv('RECOVERED_URLS') ?: 'lychee/recovered.txt';
$recoveredText = is_file($recoveredPath) ? (string) file_get_contents($recoveredPath) : '';
$split = LinkRecheck::splitRecoveredUrls($urls, $recoveredText);

foreach ($split['recovered'] as $url) {
    echo "  {$url} never answered lychee but answers the re-check -- not broken\n";
}

$urls = $split['remaining'];

if ($urls === []) {
    echo "No broken URLs left in the lychee report.\n";
    Actions::setBoolOutput('all_archived', true);
    exit(0);
}

echo 'Checking ' . count($urls) . " link(s) against the Web Archive...\n";

$archive = new WebArchive();
$result = $archive->review($urls);

foreach ($result['archived'] as $url => $snapshot) {
    Actions::notice("Archived copy available for {$url} -> {$snapshot}");
    echo "  ✓ {$url}\n      {$snapshot}\n";
}

foreach ($result['missing'] as $url) {
    Actions::warning("No Web Archive snapshot for {$url}");
    echo "  ✗ {$url}\n";
}

foreach ($result['unknown'] as $url) {
    Actions::warning("Web Archive availability could not be verified for {$url}; retry the lookup later.");
    echo "  ? {$url}\n";
}

$allArchived = $result['missing'] === [] && $result['unknown'] === [];
Actions::setBoolOutput('all_archived', $allArchived);

if ($allArchived) {
    echo "All broken links have an archived fallback.\n";
}
if ($result['missing'] !== []) {
    echo "Some broken links have no archived fallback.\n";
}
if ($result['unknown'] !== []) {
    echo "Some Web Archive lookups were inconclusive.\n";
}
