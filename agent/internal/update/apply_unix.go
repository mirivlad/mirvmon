//go:build !windows

package update

import (
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

func platformApply(staged, installed string, _ int, targetVersion, healthPath string) error {
	stop := func() error {
		return runLinuxAgentService("stop")
	}
	restart := func() error {
		if err := runLinuxAgentService("restart"); err != nil {
			return err
		}
		return runLinuxAgentService("status")
	}
	return replaceExecutable(staged, installed, stop, restart, func() error {
		return waitForTargetHealth(healthPath, targetVersion, healthCheckTimeout)
	}, stop)
}

func runLinuxAgentService(action string) error {
	return runLinuxAgentServiceCommand(
		action,
		linuxUsesSystemd(),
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
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	command := exec.CommandContext(ctx, name, arguments...)
	err := command.Run()
	if err == nil {
		return nil
	}
	if errors.Is(ctx.Err(), context.DeadlineExceeded) {
		return fmt.Errorf("%s timed out after %s: %w", filepath.Base(name), timeout, ctx.Err())
	}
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
