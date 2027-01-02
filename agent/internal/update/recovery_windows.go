//go:build windows

package update

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/svc/mgr"
)

const windowsRecoveryTask = "MirvMon Agent Recovery"

func recoveryCommand(installedPath string, ensureService bool) string {
	helper := RecoveryHelperPath(installedPath)
	command := syscall.EscapeArg(helper) + " recover-update --installed " + syscall.EscapeArg(installedPath)
	if ensureService {
		command += " --ensure-service"
	}
	return command
}

func ApplyRecoveryIntegration(installedPath string) error {
	return ConfigureServiceRecovery(installedPath)
}

// ConfigureServiceRecovery registers the trusted recovery helper with SCM
// failure actions and a boot-time SYSTEM task so a failed installed target is
// recovered without relying on that target or on the update helper process.
func ConfigureServiceRecovery(installedPath string) error {
	manager, err := mgr.Connect()
	if err != nil {
		return err
	}
	defer manager.Disconnect()
	service, err := manager.OpenService("MirvMonAgent")
	if err != nil {
		return err
	}
	defer service.Close()
	command, err := syscall.UTF16PtrFromString(recoveryCommand(installedPath, true))
	if err != nil {
		return fmt.Errorf("encode recovery command: %w", err)
	}
	delays := []time.Duration{
		time.Second,
		5 * time.Second,
		15 * time.Second,
		30 * time.Second,
		time.Minute,
	}
	actions := make([]windows.SC_ACTION, len(delays))
	for index, delay := range delays {
		actions[index] = windows.SC_ACTION{
			Type:  windows.SC_ACTION_RUN_COMMAND,
			Delay: uint32(delay / time.Millisecond),
		}
	}
	failureActions := windows.SERVICE_FAILURE_ACTIONS{
		ResetPeriod:  24 * 60 * 60,
		Command:      command,
		ActionsCount: uint32(len(actions)),
		Actions:      &actions[0],
	}
	if err := windows.ChangeServiceConfig2(
		service.Handle,
		windows.SERVICE_CONFIG_FAILURE_ACTIONS,
		(*byte)(unsafe.Pointer(&failureActions)),
	); err != nil {
		return fmt.Errorf("configure service recovery actions: %w", err)
	}
	flag := windows.SERVICE_FAILURE_ACTIONS_FLAG{FailureActionsOnNonCrashFailures: 1}
	if err := windows.ChangeServiceConfig2(
		service.Handle,
		windows.SERVICE_CONFIG_FAILURE_ACTIONS_FLAG,
		(*byte)(unsafe.Pointer(&flag)),
	); err != nil {
		return fmt.Errorf("configure service recovery flag: %w", err)
	}
	if _, err := runBoundedCommand(
		serviceCommandTimeout,
		1024,
		false,
		"schtasks.exe",
		"/Create",
		"/TN", windowsRecoveryTask,
		"/SC", "ONSTART",
		"/RU", "SYSTEM",
		"/RL", "HIGHEST",
		"/TR", recoveryCommand(installedPath, false),
		"/F",
	); err != nil {
		return fmt.Errorf("configure boot recovery task: %w", err)
	}
	return nil
}

func PlatformEnsureRecoveryIntegration(installedPath string) error {
	if err := EnsureRecoveryHelper(installedPath); err != nil {
		return err
	}
	if !ShouldConfigureServiceRecovery(installedPath) {
		return nil
	}
	return ConfigureServiceRecovery(installedPath)
}

func ShouldConfigureServiceRecovery(installedPath string) bool {
	programFiles := os.Getenv("ProgramW6432")
	if programFiles == "" {
		programFiles = os.Getenv("ProgramFiles")
	}
	if programFiles == "" {
		return false
	}
	expected := filepath.Join(programFiles, "MirvMon", "Agent", "mirvmon-agent.exe")
	return strings.EqualFold(filepath.Clean(installedPath), filepath.Clean(expected))
}
