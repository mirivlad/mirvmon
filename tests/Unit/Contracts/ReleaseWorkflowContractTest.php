<?php

declare(strict_types=1);

namespace Tests\Unit\Contracts;

use PHPUnit\Framework\TestCase;

final class ReleaseWorkflowContractTest extends TestCase
{
    public function testFourComponentHotfixTagsAreHandledByReleaseLifecycle(): void
    {
        $root = dirname(__DIR__, 3);
        $script = (string) file_get_contents($root . '/tools/release_lifecycle.py');
        $ci = (string) file_get_contents($root . '/.github/workflows/ci.yml');

        self::assertStringContainsString(
            'r"^v(\d+)\.(\d+)\.(\d+)(?:\.(\d+))?$"',
            $script
        );
        self::assertStringContainsString('tags', $script);
        self::assertStringContainsString('latest', $script);
        self::assertStringContainsString('tools/release_lifecycle.py', $ci);
        self::assertStringNotContainsString('docker/metadata-action', $ci);
    }
}
