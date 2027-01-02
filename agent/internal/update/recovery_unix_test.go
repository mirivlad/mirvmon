//go:build !windows

package update

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func withLinuxRecoveryTestConfig(
	t *testing.T,
	layout linuxRecoveryLayout,
	systemd bool,
	systemctl func(time.Duration, ...string) error,
	systemdRun func(time.Duration, ...string) error,
	initRunner func(time.Duration, string, ...string) error,
) {
	t.Helper()
	previousLayout := linuxRecovery
	previousDetector := detectSystemd
	previousSystemctl := linuxSystemctl
	previousSystemdRun := linuxSystemdRun
	previousInitRunner := linuxInitRunner
	linuxRecovery = layout
	detectSystemd = func() bool { return systemd }
	if systemctl != nil {
		linuxSystemctl = systemctl
	}
	if systemdRun != nil {
		linuxSystemdRun = systemdRun
	}
	if initRunner != nil {
		linuxInitRunner = initRunner
	}
	t.Cleanup(func() {
		linuxRecovery = previousLayout
		detectSystemd = previousDetector
		linuxSystemctl = previousSystemctl
		linuxSystemdRun = previousSystemdRun
		linuxInitRunner = previousInitRunner
	})
}

func makeLayout(t *testing.T) (linuxRecoveryLayout, string) {
	t.Helper()
	root := t.TempDir()
	layout := linuxRecoveryLayout{
		unitDir:    filepath.Join(root, "etc", "systemd", "system"),
		initDir:    filepath.Join(root, "etc", "init.d"),
		stateDir:   filepath.Join(root, "var", "lib", "mirvmon-agent"),
		configPath: filepath.Join(root, "etc", "mirvmon-agent", "config.json"),
	}
	for _, directory := range []string{
		layout.unitDir, layout.initDir, layout.stateDir,
		filepath.Dir(layout.configPath),
	} {
		if err := os.MkdirAll(directory, 0755); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(layout.configPath, []byte("config-preserved"), 0600); err != nil {
		t.Fatal(err)
	}
	return layout, root
}

func writeInstalledFixture(t *testing.T, root string) (string, string) {
	t.Helper()
	installDir := filepath.Join(root, "opt", "mirvmon-agent")
	if err := os.MkdirAll(installDir, 0755); err != nil {
		t.Fatal(err)
	}
	installed := filepath.Join(installDir, "mirvmon-agent")
	writeTestFile(t, installed, "old-installed", 0755)
	helper := RecoveryHelperPath(installed)
	writeTestFile(t, helper, "trusted-helper", 0755)
	return installed, helper
}

func rootSystemctlRunner(unitDir string) func(time.Duration, ...string) error {
	root := filepath.Dir(filepath.Dir(filepath.Dir(unitDir)))
	return func(timeout time.Duration, arguments ...string) error {
		if len(arguments) > 0 && arguments[0] == "daemon-reload" {
			return nil
		}
		command := append([]string{"--root=" + root}, arguments...)
		return runCommandWithTimeout(timeout, "systemctl", command...)
	}
}

func TestConfigureSystemdRecoveryMigratesOldInstallAndEnablesBootUnit(t *testing.T) {
	if _, err := exec.LookPath("systemctl"); err != nil {
		t.Skip("systemctl is unavailable")
	}
	layout, root := makeLayout(t)
	installed, helper := writeInstalledFixture(t, root)
	oldUpdateUnit := filepath.Join(layout.unitDir, "mirvmon-agent-update.service")
	oldContent := "[Service]\nExecStart=" + installed + " apply-update --config old\n"
	writeTestFile(t, oldUpdateUnit, oldContent, 0644)
	withLinuxRecoveryTestConfig(t, layout, true, rootSystemctlRunner(layout.unitDir), nil, nil)

	if err := ConfigureServiceRecovery(installed); err != nil {
		t.Fatal(err)
	}
	launcher := filepath.Join(filepath.Dir(installed), "mirvmon-agent-update-launch")
	launcherContents, err := os.ReadFile(launcher)
	if err != nil || !strings.Contains(string(launcherContents), "recover-update") {
		t.Fatalf("launcher=%q err=%v", launcherContents, err)
	}
	assertFileMode(t, launcher, 0755)
	updateUnit, err := os.ReadFile(oldUpdateUnit)
	if err != nil || string(updateUnit) != systemdUpdateUnit(installed) {
		t.Fatalf("update unit=%q err=%v", updateUnit, err)
	}
	if !strings.Contains(string(updateUnit), "ExecStart="+launcher) || !strings.Contains(string(updateUnit), "Restart=on-failure") {
		t.Fatalf("update unit not migrated: %q", updateUnit)
	}
	recoveryUnitPath := filepath.Join(layout.unitDir, "mirvmon-agent-recovery.service")
	recoveryUnit, err := os.ReadFile(recoveryUnitPath)
	if err != nil || string(recoveryUnit) != systemdRecoveryUnit(installed) {
		t.Fatalf("recovery unit=%q err=%v", recoveryUnit, err)
	}
	for _, want := range []string{
		"[Install]",
		"WantedBy=multi-user.target",
		"ConditionPathExists=" + replaceTransactionPath(installed),
		helper + " recover-update --installed " + installed,
		"Restart=on-failure",
	} {
		if !strings.Contains(string(recoveryUnit), want) {
			t.Fatalf("recovery unit missing %q: %s", want, recoveryUnit)
		}
	}
	link := filepath.Join(layout.unitDir, "multi-user.target.wants", "mirvmon-agent-recovery.service")
	if info, err := os.Lstat(link); err != nil || info.Mode()&os.ModeSymlink == 0 {
		t.Fatalf("boot unit symlink missing: info=%v err=%v", info, err)
	}
	assertFileContents(t, layout.configPath, "config-preserved")
}

func TestConfigureSystemdRecoveryUsesPrivilegedTransientMigrationInSandbox(t *testing.T) {
	if _, err := exec.LookPath("systemctl"); err != nil {
		t.Skip("systemctl is unavailable")
	}
	readOnlyLayout, root := makeLayout(t)
	installed, helper := writeInstalledFixture(t, root)
	readOnlyUnitDir := filepath.Join(root, "etc", "unit-write-blocked")
	if err := os.WriteFile(readOnlyUnitDir, []byte("not a directory"), 0644); err != nil {
		t.Fatal(err)
	}
	readOnlyLayout.unitDir = readOnlyUnitDir
	writeLayout := readOnlyLayout
	writeLayout.unitDir = filepath.Join(root, "etc", "systemd", "system")
	if err := os.MkdirAll(writeLayout.unitDir, 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(filepath.Dir(writeLayout.unitDir), 0755); err != nil {
		t.Fatal(err)
	}

	var migrationArgs []string
	withLinuxRecoveryTestConfig(t, readOnlyLayout, true,
		func(timeout time.Duration, arguments ...string) error {
			return rootSystemctlRunner(linuxRecovery.unitDir)(timeout, arguments...)
		},
		func(timeout time.Duration, arguments ...string) error {
			migrationArgs = append([]string(nil), arguments...)
			linuxRecovery = writeLayout
			return ApplyRecoveryIntegration(installed)
		},
		nil,
	)

	if err := ConfigureServiceRecovery(installed); err != nil {
		t.Fatal(err)
	}
	if len(migrationArgs) == 0 {
		t.Fatal("privileged transient migration was not invoked")
	}
	joined := strings.Join(migrationArgs, " ")
	for _, want := range []string{"--wait", "--collect", helper, "configure-recovery", "--installed", installed} {
		if !strings.Contains(joined, want) {
			t.Fatalf("systemd-run arguments %q missing %q", joined, want)
		}
	}
	if _, err := os.Stat(filepath.Join(writeLayout.unitDir, "mirvmon-agent-recovery.service")); err != nil {
		t.Fatalf("transient migration did not publish unit: %v", err)
	}
	link := filepath.Join(writeLayout.unitDir, "multi-user.target.wants", "mirvmon-agent-recovery.service")
	if _, err := os.Lstat(link); err != nil {
		t.Fatalf("transient migration did not enable boot unit: %v", err)
	}
	assertFileContents(t, readOnlyLayout.configPath, "config-preserved")
}

func TestConfigureSysVRecoveryMigratesWatcherAndPreservesConfig(t *testing.T) {
	layout, root := makeLayout(t)
	installed, helper := writeInstalledFixture(t, root)
	scriptPath := filepath.Join(layout.initDir, "mirvmon-agent-updater")
	writeTestFile(t, scriptPath, "#!/bin/sh\n# old watcher\n", 0755)
	var restarted []string
	initRunner := func(timeout time.Duration, name string, arguments ...string) error {
		restarted = append([]string{name}, arguments...)
		return nil
	}
	withLinuxRecoveryTestConfig(t, layout, false, nil, nil, initRunner)

	if err := ConfigureServiceRecovery(installed); err != nil {
		t.Fatal(err)
	}
	contents, err := os.ReadFile(scriptPath)
	if err != nil {
		t.Fatal(err)
	}
	text := string(contents)
	for _, want := range []string{
		helper,
		"recover-update --installed",
		installed,
		"apply-update --config",
		replaceTransactionPath(installed),
		"mirvmon-agent.update-transaction",
	} {
		if !strings.Contains(text, want) {
			t.Fatalf("SysV watcher missing %q:\n%s", want, text)
		}
	}
	assertFileMode(t, scriptPath, 0755)
	if err := exec.Command("sh", "-n", scriptPath).Run(); err != nil {
		t.Fatalf("SysV watcher syntax: %v\n%s", err, text)
	}
	if len(restarted) != 2 || restarted[0] != scriptPath || restarted[1] != "restart" {
		t.Fatalf("watcher restart=%v", restarted)
	}
	assertFileContents(t, layout.configPath, "config-preserved")

	// A second invocation with identical content must not restart the watcher.
	restarted = nil
	if err := ConfigureServiceRecovery(installed); err != nil {
		t.Fatal(err)
	}
	if len(restarted) != 0 {
		t.Fatalf("unchanged watcher was restarted: %v", restarted)
	}
}

func TestConfigureSysVRecoveryFailsSafelyOnWriteError(t *testing.T) {
	layout, root := makeLayout(t)
	installed, _ := writeInstalledFixture(t, root)
	scriptPath := filepath.Join(layout.initDir, "mirvmon-agent-updater")
	if err := os.MkdirAll(scriptPath, 0755); err != nil {
		t.Fatal(err)
	}
	called := false
	initRunner := func(time.Duration, string, ...string) error {
		called = true
		return nil
	}
	withLinuxRecoveryTestConfig(t, layout, false, nil, nil, initRunner)
	err := ConfigureServiceRecovery(installed)
	if err == nil {
		t.Fatal("migration unexpectedly succeeded with directory at watcher path")
	}
	if called {
		t.Fatal("watcher restart called after failed migration")
	}
	if info, statErr := os.Stat(scriptPath); statErr != nil || !info.IsDir() {
		t.Fatalf("watcher path changed on failed migration: info=%v err=%v", info, statErr)
	}
}

func TestConfigureSystemdRecoveryDoesNotCallSystemctlWhenAlreadyCurrent(t *testing.T) {
	layout, root := makeLayout(t)
	installed, _ := writeInstalledFixture(t, root)
	withLinuxRecoveryTestConfig(t, layout, true,
		func(time.Duration, ...string) error {
			return errors.New("systemctl must not run in read-only sandbox when current")
		},
		func(time.Duration, ...string) error {
			return errors.New("systemd-run must not run when current")
		},
		nil,
	)
	installDir := filepath.Dir(installed)
	if err := os.WriteFile(filepath.Join(installDir, "mirvmon-agent-update-launch"), []byte(launchScript(installed)), 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(layout.unitDir, "mirvmon-agent-update.service"), []byte(systemdUpdateUnit(installed)), 0644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(layout.unitDir, "mirvmon-agent-recovery.service"), []byte(systemdRecoveryUnit(installed)), 0644); err != nil {
		t.Fatal(err)
	}
	wants := filepath.Join(layout.unitDir, "multi-user.target.wants")
	if err := os.MkdirAll(wants, 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink("../mirvmon-agent-recovery.service", filepath.Join(wants, "mirvmon-agent-recovery.service")); err != nil {
		t.Fatal(err)
	}
	if err := ConfigureServiceRecovery(installed); err != nil {
		t.Fatal(err)
	}
}
