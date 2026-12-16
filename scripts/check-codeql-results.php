<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use LinkFoundation\Template\Pipeline\CodeqlResults;

$path = $argv[1] ?? null;
if (($argc ?? 0) !== 3 || $path === null) {
    fwrite(STDERR, "Usage: php scripts/check-codeql-results.php <report.sarif> <interpreter-directory>\n");
    exit(1);
}

try {
    CodeqlResults::checkInterpreter($argv[2] ?? '');
    $problems = CodeqlResults::problems($path);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

if ($problems !== []) {
    fwrite(STDERR, implode("\n", $problems) . "\n");
    exit(1);
}

echo "CodeQL SARIF passed the invocation, diagnostic and findings checks.\n";
