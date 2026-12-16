<?php

declare(strict_types=1);

namespace LinkFoundation\Template\Tests\Pipeline;

use LinkFoundation\Template\Pipeline\Http;
use LinkFoundation\Template\Pipeline\Packagist;
use PHPUnit\Framework\TestCase;

final class PackagistTest extends TestCase
{
    private function packagistReturning(int $status, string $body): Packagist
    {
        $http = new Http(static fn (string $method, string $url): array => [
            'status' => $status,
            'body' => $body,
        ]);

        return new Packagist($http);
    }

    public function testMetadataUrlIsLowercasedP2(): void
    {
        $packagist = new Packagist();

        self::assertSame(
            'https://repo.packagist.org/p2/link-foundation/example.json',
            $packagist->metadataUrl('Link-Foundation/Example'),
        );
    }

    public function testPublishedVersionsAreNormalised(): void
    {
        $json = json_encode([
            'packages' => [
                'vendor/pkg' => [
                    ['version' => 'v1.2.0'],
                    ['version' => '1.1.0'],
                ],
            ],
        ]);
        self::assertIsString($json);

        $versions = $this->packagistReturning(200, $json)->publishedVersions('Vendor/Pkg');

        self::assertContains('1.2.0', $versions);
        self::assertContains('1.1.0', $versions);
    }

    public function testUnknownPackageReturnsNoVersions(): void
    {
        $versions = $this->packagistReturning(404, '')->publishedVersions('vendor/missing');

        self::assertSame([], $versions);
    }

    public function testHasVersionIgnoresLeadingV(): void
    {
        $json = json_encode(['packages' => ['vendor/pkg' => [['version' => '2.0.0']]]]);
        self::assertIsString($json);
        $packagist = $this->packagistReturning(200, $json);

        self::assertTrue($packagist->hasVersion('vendor/pkg', 'v2.0.0'));
        self::assertTrue($packagist->hasVersion('vendor/pkg', '2.0.0'));
        self::assertFalse($packagist->hasVersion('vendor/pkg', '3.0.0'));
    }

    public function testUnknownEvidenceCannotAuthorizeRecovery(): void
    {
        foreach ([[403, ''], [200, '{'], [200, '{"packages":{"wrong/pkg":[]}}'], [200, '{"packages":{"vendor/pkg":[{}]}}'], [503, '']] as [$status, $body]) {
            try {
                $this->packagistReturning($status, $body)->hasVersion('vendor/pkg', '1.2.3');
                self::fail('Expected a failed read');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('vendor/pkg', $error->getMessage());
            }
        }
    }

    public function testTransientFailuresRetry(): void
    {
        $statuses = [0, 429, 404];
        $registry = new Packagist(new Http(static function () use (&$statuses): array {
            return ['status' => array_shift($statuses) ?? 400, 'body' => ''];
        }));
        self::assertFalse($registry->hasVersion('vendor/pkg', '1.2.3'));
        self::assertSame([], $statuses);
    }

    public function testDeadlineRequiresExactVersion(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('vendor/pkg 1.2.3');
        $this->packagistReturning(200, '{"packages":{"vendor/pkg":[{"version":"1.2.30"}]}}')
            ->awaitVersion('vendor/pkg', '1.2.3', 0, 1);
    }
}
