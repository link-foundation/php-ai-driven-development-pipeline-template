<?php

declare(strict_types=1);

/**
 * Poll Packagist until the released version is importable, so the GitHub Release
 * step only runs once the package is actually live.
 *
 * Packagist imports happen via webhook and can lag a few seconds behind the
 * pushed tag, so we poll rather than assume immediate availability.
 *
 * Usage:
 *   php scripts/wait-for-packagist.php --version=1.2.3 [--timeout=300] [--interval=10]
 *
 * For the template sentinel package nothing is published, so this is a no-op.
 */

require_once __DIR__ . '/bootstrap.php';

use LinkFoundation\Template\Pipeline\Cli;
use LinkFoundation\Template\Pipeline\Packagist;
use LinkFoundation\Template\Pipeline\Project;

$options = getopt('', ['version::', 'timeout::', 'interval::']);

$project = Project::locate();
$version = Cli::string($options, 'version') ?? $project->version();
$timeout = (int) (Cli::string($options, 'timeout') ?? '300');
$interval = max(1, (int) (Cli::string($options, 'interval') ?? '10'));

if ($project->isTemplateSentinel()) {
    echo "Template sentinel package: skipping Packagist availability check.\n";
    exit(0);
}

$packageName = $project->packageName();
$packagist = new Packagist();

echo "Waiting for {$packageName} {$version} to appear on Packagist (timeout {$timeout}s)...\n";

try {
    $packagist->awaitVersion($packageName, $version, $timeout, $interval);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
echo "Packagist has {$packageName} {$version}.\n";
