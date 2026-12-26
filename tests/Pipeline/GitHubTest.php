<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Tests\Pipeline;

use LinkFoundation\Template\Pipeline\GitHub;
use LinkFoundation\Template\Pipeline\Http;
use LinkFoundation\Template\Pipeline\Packagist;
use LinkFoundation\Template\Pipeline\Project;
use LinkFoundation\Template\Pipeline\ReleaseDecider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GitHubTest extends TestCase
{
    private string $directory;
    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/release-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/composer.json', '{"name":"vendor/pkg","version":"1.2.3"}');
        $this->path = (string) getenv('PATH');
        putenv('PATH=' . $this->directory . ':' . $this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        unlink($this->directory . '/gh');
        unlink($this->directory . '/composer.json');
        rmdir($this->directory);
    }

    private function stub(string $answer): GitHub
    {
        $script = <<<'SH'
            #!/bin/sh
            case "$1 $2" in
              "release create") echo "already exists" >&2; exit 1 ;;
              "api repos/owner/repo/releases/tags/v1.2.3") ;;
              *) exit 2 ;;
            esac
            SH;
        file_put_contents($this->directory . '/gh', $script . "\n" . $answer);
        chmod($this->directory . '/gh', 0o755);

        return new GitHub('owner/repo');
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function pages(): iterable
    {
        foreach ([
            'stable' => ['v1.2.3', false, false],
            'draft' => ['v1.2.3', true, false],
            'prerelease' => ['v1.2.3', false, true],
            'wrong tag' => ['v1.2.30', false, false],
        ] as $name => [$tag, $draft, $prerelease]) {
            $json = json_encode(['tag_name' => $tag, 'draft' => $draft, 'prerelease' => $prerelease], JSON_THROW_ON_ERROR);
            yield $name => ["echo '{$json}'", $name === 'stable', $name === 'prerelease'];
        }
        yield 'absent' => ['echo "gh: Not Found (HTTP 404)" >&2; exit 1', false, false];
    }

    #[DataProvider('pages')]
    public function testRecoveryAndDuplicateCreation(string $answer, bool $stable, bool $preview): void
    {
        $github = $this->stub($answer);
        $http = new Http(static fn (): array => [
            'status' => 200,
            'body' => '{"packages":{"vendor/pkg":[{"version":"1.2.3"}]}}',
        ]);
        $decider = new ReleaseDecider(new Project($this->directory), new Packagist($http), $github);
        $decision = $decider->evaluate(false);
        self::assertSame(!$stable, $decision->shouldRelease);
        self::assertSame(!$stable, $decision->skipBump);

        ob_start();
        try {
            self::assertSame($stable, $github->createRelease('v1.2.3', 'title', 'notes'));
            self::assertSame($preview, $github->createRelease('v1.2.3', 'title', 'notes', true));
        } finally {
            ob_end_clean();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function errors(): iterable
    {
        yield 'forbidden' => ['echo "gh: Forbidden (HTTP 403)" >&2; exit 1'];
        yield 'throttled' => ['echo "HTTP 429" >&2; exit 1'];
        yield 'malformed' => ['echo invalid'];
        yield 'missing flags' => ['echo \'{"tag_name":"v1.2.3"}\''];
    }

    #[DataProvider('errors')]
    public function testUnknownLookupStopsRecovery(string $answer): void
    {
        $github = $this->stub($answer);
        $this->expectException(\RuntimeException::class);
        $github->releaseExists('v1.2.3');
    }
}
