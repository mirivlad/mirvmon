<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\AgentInstallerService;
use PHPUnit\Framework\TestCase;

final class AgentInstallerServiceTest extends TestCase
{
    private AgentInstallerService $installer;

    protected function setUp(): void
    {
        $this->installer = new AgentInstallerService();
    }

    public function testLinuxInstallerDownloadsNativeBinaryMigratesStateAndSupportsSystemdAndSysV(): void
    {
        $script = $this->installer->linux(
            'https://monitor.example',
            str_repeat('a', 64)
        );

        self::assertStringContainsString(
            'https://monitor.example/agent/binaries/linux-amd64',
            $script
        );
        self::assertStringContainsString('migrate --source-config', $script);
        self::assertStringContainsString('rm -rf "$INSTALL_DIR/current"', $script);
        self::assertStringContainsString('rm -rf "$INSTALL_DIR/releases"', $script);
        self::assertStringContainsString('rm -rf "$INSTALL_DIR/venv"', $script);
        self::assertStringContainsString('rm -f "$INSTALL_DIR/agent.py" "$INSTALL_DIR/agent-launcher"', $script);

        // The installer carries its own fallback trust roots, so bootstrap
        // downloads do not depend on a legacy host having a current CA store.
        self::assertStringContainsString('CA_BUNDLE="$STAGING_DIR/ca-bundle.pem"', $script);
        self::assertStringContainsString('MIRVMON_CA_BUNDLE', $script);
        self::assertStringContainsString('# ISRG Root X1', $script);
        self::assertStringContainsString('# ISRG Root X2', $script);
        self::assertStringContainsString('--cacert "$CA_BUNDLE"', $script);
        self::assertStringContainsString('--ca-certificate="$CA_BUNDLE"', $script);
        self::assertStringNotContainsString('--insecure', $script);

        // systemd remains supported, but only when it is actually PID 1.
        self::assertStringContainsString('/proc/1/comm', $script);
        self::assertStringContainsString("= 'systemd'", $script);
        self::assertStringContainsString("INIT_SYSTEM='systemd'", $script);
        self::assertStringContainsString('User=mirvmon-agent', $script);
        self::assertStringContainsString('ExecStart=/opt/mirvmon-agent/mirvmon-agent run', $script);
        self::assertStringContainsString("UPDATE_PATH_UNIT='/etc/systemd/system/mirvmon-agent-update.path'", $script);
        self::assertStringContainsString("UPDATE_SERVICE_UNIT='/etc/systemd/system/mirvmon-agent-update.service'", $script);
        self::assertStringContainsString('PathExists=/var/lib/mirvmon-agent/update-request.json', $script);
        self::assertStringContainsString('systemctl enable mirvmon-agent-update.path', $script);
        self::assertStringContainsString(
            'install -m 0755 -o root -g root "$STAGING_DIR/mirvmon-agent" "$INSTALL_DIR/mirvmon-agent-recovery"',
            $script
        );
        self::assertStringContainsString(
            'ExecStart=/opt/mirvmon-agent/mirvmon-agent-update-launch',
            $script
        );
        self::assertStringContainsString(
            "RECOVERY_SERVICE_UNIT='/etc/systemd/system/mirvmon-agent-recovery.service'",
            $script
        );
        self::assertStringContainsString(
            'ExecStart=/opt/mirvmon-agent/mirvmon-agent-recovery recover-update --installed /opt/mirvmon-agent/mirvmon-agent',
            $script
        );
        self::assertStringContainsString('systemctl enable mirvmon-agent-recovery.service', $script);
        self::assertStringContainsString('mirvmon-agent-update-launch', $script);
        self::assertStringContainsString('mirvmon-agent.update-transaction', $script);
        self::assertStringContainsString('recover-update --installed "$INSTALLED"', $script);
        self::assertStringContainsString('Restart=on-failure', $script);
        self::assertStringContainsString('WantedBy=multi-user.target', $script);

        // Non-systemd Linux gets an LSB-compatible service and a privileged
        // fixed-purpose update watcher rather than losing self-update support.
        self::assertStringContainsString("INIT_SCRIPT='/etc/init.d/mirvmon-agent'", $script);
        self::assertStringContainsString("UPDATER_INIT_SCRIPT='/etc/init.d/mirvmon-agent-updater'", $script);
        self::assertStringContainsString('### BEGIN INIT INFO', $script);
        self::assertStringContainsString('# Provides:          mirvmon-agent', $script);
        self::assertStringContainsString('start-stop-daemon --start', $script);
        self::assertStringContainsString('update-rc.d mirvmon-agent defaults', $script);
        self::assertStringContainsString('chkconfig --add mirvmon-agent', $script);
        self::assertStringContainsString('service mirvmon-agent status', $script);
        self::assertStringContainsString(
            '/opt/mirvmon-agent/mirvmon-agent apply-update --config /etc/mirvmon-agent/config.json --request /var/lib/mirvmon-agent/update-request.json --installed /opt/mirvmon-agent/mirvmon-agent',
            $script
        );

        self::assertStringContainsString('User=root', $script);
        self::assertStringContainsString('ReadOnlyDirectories=/', $script);
        self::assertStringContainsString('ReadWriteDirectories=/opt/mirvmon-agent /var/lib/mirvmon-agent', $script);
        self::assertStringNotContainsString('A systemd host is required.', $script);
        self::assertStringNotContainsString('python', mb_strtolower($script));
        self::assertStringNotContainsString('?token=', $script);
    }

    public function testLinuxRecoveryBootUnitCanBeEnabledInIsolatedSystemdRoot(): void
    {
        $script = $this->installer->linux('https://monitor.example', str_repeat('a', 64));
        if (preg_match("/cat > \"\\\$RECOVERY_SERVICE_UNIT\" <<'MIRVMON_RECOVERY_SERVICE'\n(.*?)\nMIRVMON_RECOVERY_SERVICE\n/s", $script, $matches) !== 1) {
            self::fail('Recovery unit heredoc is missing from the Linux installer.');
        }
        $unit = $matches[1];
        self::assertStringContainsString('[Install]', $unit);
        self::assertStringContainsString('WantedBy=multi-user.target', $unit);

        exec('command -v systemctl 2>/dev/null', $output, $status);
        if ($status !== 0) {
            self::markTestSkipped('systemctl is unavailable.');
        }
        $root = sys_get_temp_dir() . '/mirvmon-unitroot-' . bin2hex(random_bytes(6));
        $unitDir = $root . '/etc/systemd/system';
        if (!mkdir($unitDir, 0755, true) && !is_dir($unitDir)) {
            self::fail('Cannot create isolated unit root.');
        }
        try {
            file_put_contents($unitDir . '/mirvmon-agent-recovery.service', $unit . "\n");
            exec('systemctl --root=' . escapeshellarg($root) . ' enable mirvmon-agent-recovery.service 2>&1', $enableOutput, $enableStatus);
            self::assertSame(0, $enableStatus, implode("\n", $enableOutput));
            $link = $unitDir . '/multi-user.target.wants/mirvmon-agent-recovery.service';
            self::assertTrue(is_link($link), 'systemctl --root enable did not create the boot wants symlink.');
        } finally {
            if (is_dir($root)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($iterator as $entry) {
                    if ($entry->isDir() && !$entry->isLink()) {
                        rmdir($entry->getPathname());
                    } else {
                        unlink($entry->getPathname());
                    }
                }
                rmdir($root);
            }
        }
    }
}
