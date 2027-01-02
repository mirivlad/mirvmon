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
            'tests/Acceptance/run-db-upgrade.sh',
            'tests/Acceptance/run-compose-upgrade.sh',
        ] as $file) {
            self::assertStringContainsString(
                $fragment,
                (string) file_get_contents($this->root . '/' . $file),
                $file
            );
        }
        self::assertFileExists($this->root . '/.trivyignore-db.yaml');
        self::assertFileExists($this->root . '/tests/Acceptance/run-db-upgrade.sh');
        self::assertFileExists($this->root . '/tests/Acceptance/run-compose-upgrade.sh');
        self::assertFileExists(
            $this->root . '/tests/Acceptance/fixtures/v0.11.0-compose.yml'
        );
    }

    public function testCiScansBothAppArchitecturesAndPinnedDatabaseWithCompleteness(): void
    {
        $ci = (string) file_get_contents($this->root . '/.github/workflows/ci.yml');

        self::assertGreaterThanOrEqual(3, substr_count($ci, 'pull: true'));
        self::assertStringContainsString('bash tools/install_ci_tools.sh', $ci);
        self::assertStringContainsString(
            "python3 -m unittest discover -s tests/Security -p 'test_*.py' -v",
            $ci
        );
        self::assertStringContainsString('EXPECTED_ARTIFACT=mirvmon:test', $ci);
        self::assertStringContainsString('EXPECTED_IMAGE_ID=', $ci);
        self::assertStringContainsString('EXPECTED_IMAGE_IDS_FILE', $ci);
        self::assertStringContainsString('database-image:', $ci);
        self::assertStringContainsString('IMAGE_PROFILE: database', $ci);
        self::assertStringContainsString(
            'EXCEPTIONS_FILE: .trivyignore-db.yaml',
            $ci
        );
        self::assertStringContainsString(
            'tests/Acceptance/run-db-upgrade.sh',
            $ci
        );
        self::assertStringContainsString(
            'tests/Acceptance/run-compose-upgrade.sh',
            $ci
        );
        self::assertStringContainsString(
            'trivy_arch="ARM64"',
            (string) file_get_contents($this->root . '/tools/install_ci_tools.sh')
        );
    }

    public function testPublicationBuildsAndScansOciLayoutBeforeAnyPublicPush(): void
    {
        $ci = (string) file_get_contents($this->root . '/.github/workflows/ci.yml');
        $oci = $this->jobBlock($ci, 'publish-oci');
        $image = $this->jobBlock($ci, 'publish-image');
        $release = $this->jobBlock($ci, 'publish-release');

        self::assertStringNotContainsString('publish-platform:', $ci);
        self::assertStringNotContainsString('publish-manifest:', $ci);
        self::assertStringNotContainsString('docker/metadata-action', $ci);
        self::assertStringNotContainsString('push-by-digest=true', $ci);

        $build = strpos($oci, 'Build candidate OCI archive without public push');
        $scan = strpos($oci, 'Scan candidate OCI layout before upload or publication');
        $upload = strpos($oci, 'Upload verified candidate OCI layout');
        self::assertNotFalse($build);
        self::assertNotFalse($scan);
        self::assertNotFalse($upload);
        self::assertTrue($build < $scan && $scan < $upload);
        self::assertStringContainsString('outputs: type=oci,dest=', $oci);
        self::assertStringContainsString('provenance: mode=max', $oci);
        self::assertStringContainsString('sbom: true', $oci);
        self::assertStringContainsString('tools/oci_image.py inspect', $oci);
        self::assertStringContainsString('TRIVY_INPUT:', $oci);
        self::assertStringNotContainsString('docker/build-push-action', $image);
        self::assertStringContainsString('needs: [publish-oci, database-image]', $image);
        self::assertStringContainsString('tools/oci_image.py combine', $image);
        self::assertStringContainsString(
            'combined["platforms"][pl] == info for e in expected',
            $image
        );
        self::assertStringNotContainsString('info["platforms"][pl]', $image);
        self::assertStringContainsString('tools/publish_image.py', $image);
        self::assertStringContainsString('verified-image', $image);
        self::assertStringContainsString('needs: publish-image', $release);
        self::assertStringContainsString('tools/release_lifecycle.py', $release);
        self::assertStringContainsString('concurrency:', $release);
        self::assertStringContainsString('packages: write', $release);
        self::assertStringContainsString('contents: write', $release);

        $publisher = (string) file_get_contents($this->root . '/tools/publish_image.py');
        self::assertStringContainsString('extract_platform_layout', $publisher);
        $localScan = strpos($publisher, 'remote=False');
        $push = strpos($publisher, '"push", str(layout), remote_ref');
        $remoteVerify = strpos($publisher, 'verify_remote_layout(');
        $remoteScan = strpos($publisher, 'remote=True');
        self::assertNotFalse($localScan);
        self::assertNotFalse($push);
        self::assertNotFalse($remoteVerify);
        self::assertNotFalse($remoteScan);
        self::assertTrue($localScan < $push && $push < $remoteVerify && $remoteVerify < $remoteScan);
    }

    public function testReleaseLifecycleUsesConfirmedPublishedReleasesAndResumeSafePromotion(): void
    {
        $script = (string) file_get_contents($this->root . '/tools/release_lifecycle.py');

        self::assertStringContainsString('_stable_releases', $script);
        self::assertStringContainsString('/releases', $script);
        self::assertStringContainsString('mirvmon-image-digest', $script);
        self::assertStringContainsString('force-with-lease', $script);
        self::assertStringContainsString('update_stable_branch', $script);
        self::assertStringContainsString('confirmed_manifest_absent', $script);
        self::assertStringContainsString('MANIFEST_UNKNOWN', $script);
        self::assertStringContainsString('timeout=60', $script);
        self::assertStringNotContainsString('git tag --list', $script);
    }

    public function testSecurityReportAndScanArtifactsAreNotBakedIntoRuntime(): void
    {
        $dockerignore = (string) file_get_contents($this->root . '/.dockerignore');
        self::assertStringContainsString('.trivyignore.yaml', $dockerignore);
        self::assertStringContainsString('.trivyignore-db.yaml', $dockerignore);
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
            '2027-03-31',
            'sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb',
            'sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135',
            'publish-oci',
            'publish-image',
            'publish-release',
            '.trivyignore-db.yaml',
            'CVE-2025-68121',
            'ALTER EXTENSION timescaledb UPDATE',
            'tests/Acceptance/run-db-upgrade.sh',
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
        $next = preg_match(
            '/\n  [a-z][a-z0-9-]*:\n/',
            $workflow,
            $match,
            PREG_OFFSET_CAPTURE,
            $start + 1
        );
        if ($next === 1) {
            return substr($workflow, $start, $match[0][1] - $start);
        }
        return substr($workflow, $start);
    }
}
