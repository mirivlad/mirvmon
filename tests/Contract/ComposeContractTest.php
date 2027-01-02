<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\TestCase;

final class ComposeContractTest extends TestCase
{
    private string $compose;
    private string $dockerfile;
    private string $caddyfile;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->compose = (string) file_get_contents($root . '/docker/docker-compose.yml');
        $this->dockerfile = (string) file_get_contents($root . '/docker/Dockerfile');
        $this->caddyfile = (string) file_get_contents($root . '/docker/Caddyfile');
    }

    public function testProductionStackContainsExactlyAppAndDatabase(): void
    {
        preg_match('/^services:\R(?<services>.*?)(?=^volumes:)/ms', $this->compose, $match);
        self::assertArrayHasKey('services', $match);

        preg_match_all('/^  ([a-z][a-z0-9_-]*):\s*$/m', $match['services'], $names);
        self::assertSame(['app', 'db'], $names[1]);
    }

    public function testDatabaseIsPinnedPersistentHealthyAndNotPublished(): void
    {
        $database = $this->serviceBlock('db');

        self::assertStringContainsString(
            'timescale/timescaledb:2.28.5-pg17@sha256:0851c38001aa5468ff0534a4eeac72e28a91c68f183bc70a01459a4bc1e8f135',
            $database
        );
        self::assertStringContainsString('healthcheck:', $database);
        self::assertStringContainsString(
            'head -1 /var/lib/postgresql/data/postmaster.pid | grep -qx 1',
            $database
        );
        self::assertStringContainsString('pg_isready', $database);
        self::assertStringContainsString('db_data:/var/lib/postgresql/data', $database);
        self::assertStringNotContainsString("\n    ports:", $database);
    }

    public function testApplicationIsRootlessHealthyAndBoundToLoopbackByDefault(): void
    {
        $application = $this->serviceBlock('app');

        self::assertStringContainsString('ghcr.io/mirivlad/mirvmon:latest', $application);
        self::assertStringNotContainsString("\n    build:", $application);
        self::assertStringContainsString('127.0.0.1', $application);
        self::assertStringContainsString('healthcheck:', $application);
        self::assertStringContainsString('/readyz', $application);
        self::assertStringContainsString('WEBSITE_CHECK_LOOP_INTERVAL', $application);
        self::assertStringContainsString('host.docker.internal:host-gateway', $application);
        self::assertStringContainsString('read_only: true', $application);
        self::assertStringContainsString('no-new-privileges:true', $application);
        self::assertStringContainsString('SERVER_NAME: ":8080"', $application);
        self::assertStringContainsString(
            'SESSION_SECURE: "${SESSION_SECURE:-1}"',
            $application
        );
        self::assertStringContainsString('mem_limit:', $application);
        self::assertStringContainsString('cpus:', $application);
        self::assertStringContainsString('USER app', $this->dockerfile);
        // The FrankenPHP base image probes the Caddy admin API, which the
        // Caddyfile disables, so the image must declare its own check.
        self::assertMatchesRegularExpression(
            '/^HEALTHCHECK .*\R\s+CMD curl .*\/readyz/m',
            $this->dockerfile
        );
        self::assertStringContainsString('admin off', $this->caddyfile);
        self::assertStringContainsString(
            'SETUP_TOKEN: "${SETUP_TOKEN:?Set SETUP_TOKEN in Portainer or .env}"',
            $application
        );
    }

    public function testRuntimeImagesAreCurrentAndSecured(): void
    {
        self::assertStringContainsString(
            'dunglas/frankenphp:1.14.3-php8.5-trixie@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb',
            $this->dockerfile
        );
        self::assertStringContainsString(
            'version_compare(PHP_VERSION, "8.5.14", ">=")',
            $this->dockerfile
        );
        self::assertStringContainsString(
            'composer:2.10.3@sha256:2cf275428757e5435a667bfc0d038b14520ca02be2b1b70d44a05c8c19e2de48',
            $this->dockerfile
        );
        self::assertStringContainsString(
            'apt-get purge -y --auto-remove',
            $this->dockerfile
        );
        self::assertStringContainsString('linux-libc-dev', $this->dockerfile);
    }

    public function testNonReleaseContainerVersionsStillMatchAgentManifestContract(): void
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/ci.yml');

        self::assertStringContainsString('ARG APP_VERSION=v0.0.0-development', $this->dockerfile);
        self::assertStringContainsString("|| 'v0.0.0-ci'", $workflow);
        self::assertStringNotContainsString("|| 'ci'", $workflow);
    }

    public function testNativeAgentArtifactsAreBuiltFromPinnedGoToolchains(): void
    {
        self::assertStringContainsString(
            'golang:1.26.12-bookworm@sha256:d82c8c8dab5c865232fec0667bc1d1e7796800739ec1cac0c9ba88dd744adeb0',
            $this->dockerfile
        );
        self::assertStringContainsString(
            'golang:1.20.14-bookworm@sha256:9fa9101141c01e9440216d32eb2b380b3c3079bea07aeab3546020cc91b3662c',
            $this->dockerfile
        );
        self::assertStringContainsString('AS agent-modern', $this->dockerfile);
        self::assertStringContainsString('AS agent-legacy', $this->dockerfile);
        self::assertStringContainsString('GOAMD64=v1', $this->dockerfile);
        self::assertStringContainsString('manifest.json', $this->dockerfile);
        self::assertStringContainsString('COPY --from=agent-dist /out /app/agent-dist', $this->dockerfile);
    }

    public function testPersistentTwigCacheIsInvalidatedOnImageStart(): void
    {
        $entrypoint = (string) file_get_contents(
            dirname(__DIR__, 2) . '/docker/entrypoint.sh'
        );

        self::assertStringContainsString(
            'find "$twig_cache_directory" -mindepth 1 -delete',
            $entrypoint
        );
    }

    public function testSelfHostedBrowserAssetsReceiveExplicitCachePolicy(): void
    {
        self::assertStringContainsString('/vendor/*', $this->caddyfile);
        self::assertStringContainsString('/favicon.png', $this->caddyfile);
        self::assertStringContainsString(
            'Cache-Control "public, max-age=3600"',
            $this->caddyfile
        );
    }

    private function serviceBlock(string $service): string
    {
        preg_match(
            '/^  ' . preg_quote($service, '/') . ':\R(?<block>(?: {4}.*\R?)*)/m',
            $this->compose,
            $match
        );
        self::assertArrayHasKey('block', $match);

        return $match['block'];
    }
}
