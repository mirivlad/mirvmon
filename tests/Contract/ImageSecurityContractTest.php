<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\TestCase;

final class ImageSecurityContractTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testDatabaseImagePinMatchesComposeCiAndAcceptance(): void
    {
        $fragment = 'timescale/timescaledb:2.28.5-pg17@sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135';

        foreach ([
            'docker/docker-compose.yml',
            'docker/docker-compose.build.yml',
            '.github/workflows/ci.yml',
            'tests/Acceptance/run-backup-dr.sh',
        ] as $file) {
            self::assertStringContainsString(
                $fragment,
                (string) file_get_contents($this->root . '/' . $file),
                $file
            );
        }
    }

    public function testCiPullsBuildsAndScansBothFinalArchitectures(): void
    {
        $ci = (string) file_get_contents($this->root . '/.github/workflows/ci.yml');

        self::assertGreaterThanOrEqual(3, substr_count($ci, 'pull: true'));
        self::assertStringContainsString(
            "python3 -m unittest discover -s tests/Security -p 'test_*.py' -v",
            $ci
        );
        self::assertStringContainsString(
            'bash tools/check_image_security.sh mirvmon:test linux/amd64',
            $ci
        );
        self::assertStringContainsString(
            'bash tools/check_image_security.sh mirvmon:test-arm64 linux/arm64',
            $ci
        );
        self::assertStringContainsString('TRIVY_IMAGE_SRC: remote', $ci);
        self::assertStringContainsString('trivy_arch="ARM64"', $ci);
        self::assertStringContainsString('Linux-${trivy_arch}.tar.gz', $ci);
        self::assertStringContainsString(
            'bash tools/check_image_security.sh "ghcr.io/${{ github.repository }}@${IMAGE_DIGEST}" "${{ matrix.platform }}"',
            $ci
        );
    }

    public function testPublishedDigestIsScannedBeforeTagPromotion(): void
    {
        $ci = (string) file_get_contents($this->root . '/.github/workflows/ci.yml');
        $platform = $this->jobBlock($ci, 'publish-platform');
        $manifest = $this->jobBlock($ci, 'publish-manifest');

        $build = strpos($platform, 'id: build');
        $scan = strpos($platform, 'Scan published digest before tag promotion');
        $export = strpos($platform, 'Export image digest');
        $upload = strpos($platform, 'Upload image digest');
        self::assertNotFalse($build);
        self::assertNotFalse($scan);
        self::assertNotFalse($export);
        self::assertNotFalse($upload);
        self::assertTrue($build < $scan && $scan < $export && $export < $upload);
        self::assertStringContainsString(
            'outputs: type=image,name=ghcr.io/${{ github.repository }},push-by-digest=true,name-canonical=true,push=true',
            $platform
        );

        self::assertStringContainsString('needs: publish-platform', $manifest);
        self::assertStringContainsString('concurrency:', $manifest);
        self::assertStringContainsString('Decide whether latest may be promoted', $manifest);
        self::assertStringContainsString('ALLOW_LATEST', $manifest);
        self::assertStringContainsString('docker buildx imagetools create', $manifest);
        self::assertStringNotContainsString('docker/build-push-action', $manifest);
        self::assertStringContainsString('needs: publish-manifest', $ci);
    }

    public function testLatestPromotionOnlyUsesHighestStableVerifiedRelease(): void
    {
        $ci = (string) file_get_contents($this->root . '/.github/workflows/ci.yml');
        $manifest = $this->jobBlock($ci, 'publish-manifest');

        self::assertStringContainsString("git tag --list 'v*'", $manifest);
        self::assertStringContainsString('sort -V', $manifest);
        self::assertStringContainsString('allow=true', $manifest);
        self::assertStringContainsString('allow=false', $manifest);
        self::assertStringContainsString('Skipping latest promotion', $manifest);
        self::assertStringContainsString(
            'type=raw,value=latest,enable=${{ !contains(github.ref_name, \'-\') }}',
            $manifest
        );
    }

    public function testSecurityReportAndImagesAreNotBakedIntoRuntime(): void
    {
        $dockerignore = (string) file_get_contents($this->root . '/.dockerignore');
        self::assertStringContainsString('.trivyignore.yaml', $dockerignore);
        self::assertStringContainsString('tools', $dockerignore);

        $report = (string) file_get_contents(
            $this->root . '/docs/docker-image-security.md'
        );
        foreach ([
            'Trivy 0.77.0',
            'PHP 8.5.14',
            'FrankenPHP 1.14.3',
            'Go 1.26.12',
            'Composer 2.10.3',
            'TimescaleDB 2.28.5',
            '2027-06-30',
            'sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb',
            'sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135',
        ] as $needle) {
            self::assertStringContainsString($needle, $report);
        }

        $readme = (string) file_get_contents($this->root . '/docker/README.md');
        self::assertStringContainsString('../docs/docker-image-security.md', $readme);
    }

    private function jobBlock(string $workflow, string $job): string
    {
        $start = strpos($workflow, "\n  {$job}:\n");
        self::assertNotFalse($start, "Job {$job} not found");
        $next = preg_match('/\n  [a-z][a-z0-9-]*:\n/', $workflow, $match, PREG_OFFSET_CAPTURE, $start + 1);
        if ($next === 1) {
            return substr($workflow, $start, $match[0][1] - $start);
        }
        return substr($workflow, $start);
    }
}
