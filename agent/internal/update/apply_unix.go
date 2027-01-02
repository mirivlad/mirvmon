//go:build !windows

package update

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

func platformApply(staged, installed string, _ int, targetVersion, healthPath string) error {
	return replaceExecutable(staged, installed, platformService.stop, platformService.restart, func() error {
		return waitForTargetHealth(healthPath, targetVersion, healthCheckTimeout)
	}, platformService.stop)
}

func platformServiceOperations() serviceOperations {
	return serviceOperations{
		stop:    platformStopAgent,
		restart: platformRestartAgent,
		ensure:  platformEnsureAgent,
	}
}

func platformStopAgent() error {
	return runLinuxAgentService("stop")
}

func platformRestartAgent() error {
	if err := runLinuxAgentService("restart"); err != nil {
		return err
	}
	return runLinuxAgentService("status")
}

func platformEnsureAgent() error {
	if err := runLinuxAgentService("status"); err == nil {
		return nil
	}
	if err := runLinuxAgentService("start"); err != nil {
		return err
	}
	return runLinuxAgentService("status")
}

// PlatformEnsureRecoveryIntegration is a Windows service-start migration hook.
func PlatformEnsureRecoveryIntegration(string) error { return nil }

// ShouldConfigureServiceRecovery limits runtime service migration to the
// canonical root-installed agent path.
func ShouldConfigureServiceRecovery(installedPath string) bool {
	return filepath.Clean(installedPath) == "/opt/mirvmon-agent/mirvmon-agent"
}

// PlatformWaitForProcessExit is used by the Windows recovery watchdog.
func PlatformWaitForProcessExit(int) error { return nil }

var detectSystemd = linuxUsesSystemd

func runLinuxAgentService(action string) error {
	return runLinuxAgentServiceCommand(
		action,
		detectSystemd(),
		"/etc/init.d/mirvmon-agent",
		exec.LookPath,
		serviceCommandTimeout,
	)
}

func runLinuxAgentServiceCommand(
	action string,
	systemd bool,
	initScript string,
	lookPath func(string) (string, error),
	timeout time.Duration,
) error {
	if systemd {
		if action == "status" {
			return runCommandWithTimeout(timeout, "systemctl", "is-active", "--quiet", "mirvmon-agent.service")
		}
		return runCommandWithTimeout(timeout, "systemctl", action, "mirvmon-agent.service")
	}
	if info, err := os.Stat(initScript); err == nil && !info.IsDir() {
		return runCommandWithTimeout(timeout, initScript, action)
	}
	if _, err := lookPath("service"); err == nil {
		return runCommandWithTimeout(timeout, "service", "mirvmon-agent", action)
	}
	return errors.New("no supported Linux service manager found")
}

func runCommandWithTimeout(timeout time.Duration, name string, arguments ...string) error {
	_, err := runBoundedCommand(timeout, 1024, false, name, arguments...)
	return err
}

func linuxUsesSystemd() bool {
	contents, err := os.ReadFile("/proc/1/comm")
	if err != nil || strings.TrimSpace(string(contents)) != "systemd" {
		return false
	}
	_, err = exec.LookPath("systemctl")
	return err == nil
}

// PlatformRecoverHandoff is unnecessary on Linux because the agent keeps
// running while a separate root-owned systemd or SysV updater applies the
// fixed update request.
func PlatformRecoverHandoff(int) error { return nil }
