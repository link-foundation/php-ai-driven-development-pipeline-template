<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Tests\Pipeline;

use LinkFoundation\Template\Pipeline\Process;
use PHPUnit\Framework\TestCase;

final class WorkflowRecoveryTest extends TestCase
{
    private function source(string $file): string
    {
        $contents = file_get_contents(\dirname(__DIR__, 2) . '/.github/' . $file);
        self::assertIsString($contents);

        return $contents;
    }

    public function testTemplatesUseFrozenLocksOutsideTheReleaseWorkflow(): void
    {
        $workflow = $this->source('workflows/templates.yml');
        self::assertStringContainsString('deno install --frozen-lockfile', $workflow);
        self::assertStringContainsString('dotnet restore docs/case-studies/issue-1/data/templates/csharp/MyPackage.sln --locked-mode', $workflow);
        self::assertSame(2, substr_count($workflow, 'cargo test --locked') + substr_count($workflow, 'cargo test --manifest-path pipeline/Cargo.toml --locked'));
        self::assertStringNotContainsString('git restore', $workflow);
        self::assertStringNotContainsString('data/templates/js', $this->source('workflows/release.yml'));
    }

    public function testPagesRetriesMissingLookupButRequiresVerifiedCurrentBytes(): void
    {
        $workflow = $this->source('workflows/docs.yml');
        $steps = explode('      - name: ', $workflow);
        $downloads = array_filter($steps, static fn (string $step): bool => str_contains($step, 'uses: actions/download-artifact@'));
        self::assertCount(2, $downloads);
        foreach ([
            [[null, 'current'], true],
            [[null, null], false],
            [[null, 'corrupt'], false],
        ] as [$responses, $expected]) {
            $verified = false;
            foreach ($downloads as $step) {
                self::assertStringContainsString('name: docs-site', $step);
                if (!str_contains($step, 'continue-on-error: true')) {
                    self::assertStringContainsString("if: steps.download.outcome == 'failure'", $step);
                }
                // Mock selection of the same artifact ID and lookup by ID.
                $selected = ['docs-site' => 42];
                $lookup = [42 => array_shift($responses)];
                $bytes = $lookup[$selected['docs-site']];
                if ($bytes !== null && ($bytes === 'current' || !str_contains($step, 'digest-mismatch: error'))) {
                    $verified = true;
                    break;
                }
                if (!str_contains($step, 'continue-on-error: true')) {
                    break;
                }
            }
            self::assertSame($expected, $verified);
            self::assertSame([], $responses);
        }
    }

    public function testBunRetriesOnceAndRejectsAbsentOrWrongExecutable(): void
    {
        $action = $this->source('actions/setup-bun-verified/action.yml');
        self::assertSame(2, substr_count($action, 'oven-sh/setup-bun@0c5077e51419868618aeaa5fe8019c62421857d6'));
        self::assertSame(2, substr_count($action, "if: steps.first.outputs.bun-path == '' || steps.first.outcome == 'failure'"));
        self::assertSame(1, substr_count($action, 'continue-on-error: true'));
        self::assertStringContainsString('run: sleep 5', $action);
        self::assertSame(2, substr_count($action, 'no-cache: ${{ inputs.no-cache }}'));
        $verify = explode('run: |', $action)[1];
        $version = Process::mustRun(['bash', '--version'])->output();
        foreach ([['', $version, false], ['/bin/bash', '1.4.4', false], ['/bin/bash', $version, true]] as [$binary, $expected, $ok]) {
            $result = Process::run(['env', "BINARY={$binary}", "EXPECTED={$expected}", 'bash', '-ec', 'bun() { bash --version; }' . "\n" . $verify]);
            self::assertSame($ok, $result->ok());
        }
    }

    public function testAuditOverridesInheritedStorageAndPropagatesFindings(): void
    {
        $workflow = $this->source('workflows/workflows.yml');
        $audit = explode('- name: Audit for pedantic-only high-severity findings', $workflow)[1];
        $environment = [];
        foreach (['PIPX_HOME' => '', 'PIPX_SHARED_LIBS' => '/shared', 'PIPX_BIN_DIR' => '/bin'] as $name => $suffix) {
            $path = '/zizmor-pipx' . $suffix;
            self::assertStringContainsString($name . ': ${{ runner.temp }}' . $path, $audit);
            $environment[] = $name . '=/tmp' . $path;
        }
        $command = explode("\n\n", explode('run: |', $audit)[1])[0];
        $mock = <<<'BASH'
            pipx() {
              test "$PIPX_SHARED_LIBS" = "$PIPX_HOME/shared" || return 1
              test "$PIPX_BIN_DIR" = "$PIPX_HOME/bin" || return 1
              test "$1 $2" = "run zizmor==1.34.0" || return 1
              return 17
            }
            BASH;
        $result = Process::run(['env', 'PIPX_HOME=/sys', ...$environment, 'bash', '-ec', $mock . "\n" . $command]);
        self::assertSame(17, $result->exitCode);
    }
}
