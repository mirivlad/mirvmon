//go:build linux

package collector

import (
	"bytes"
	"context"
	"errors"
	"os"
	"os/exec"
	"sort"
	"strings"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

func runSmartctl(ctx context.Context, device string) (string, string, error) {
	command := exec.CommandContext(ctx, "smartctl", "-j", "-H", "-A", "-i", device)
	var stdout, stderr bytes.Buffer
	command.Stdout = &stdout
	command.Stderr = &stderr
	err := command.Run()
	return stdout.String(), stderr.String(), err
}

func (collector *linuxCollector) collectSmart(ctx context.Context) protocol.StorageSmartHealth {
	devices, discoveryStatus, discoveryReason, truncated := collector.discoverStorageDevices()
	if discoveryStatus != "" {
		return protocol.StorageSmartHealth{
			Status: discoveryStatus, Reason: discoveryReason, Devices: []protocol.StorageDevice{},
		}
	}
	if len(devices) == 0 {
		return protocol.StorageSmartHealth{Status: "not_present", Devices: []protocol.StorageDevice{}}
	}

	if collector.source.lookPath == nil {
		return unsupportedSmartDevices(devices, "smartctl_missing")
	}
	if _, err := collector.source.lookPath("smartctl"); err != nil {
		return unsupportedSmartDevices(devices, "smartctl_missing")
	}

	budgetContext, cancelBudget := context.WithTimeout(ctx, collector.smartBudget())
	defer cancelBudget()
	results := make([]protocol.StorageDevice, 0, len(devices))
	for _, name := range devices {
		if budgetContext.Err() != nil {
			results = append(results, missingSmartDevice(name, "unknown", "budget_exhausted"))
			continue
		}
		deviceContext, cancelDevice := context.WithTimeout(budgetContext, collector.perDeviceSmartTimeout())
		stdout, stderr, err := collector.executeSmartctl(deviceContext, "/dev/"+name)
		deviceContextErr := deviceContext.Err()
		cancelDevice()
		if deviceContextErr == context.DeadlineExceeded {
			reason := "timeout"
			if budgetContext.Err() != nil {
				reason = "budget_exhausted"
			}
			results = append(results, missingSmartDevice(name, "unknown", reason))
			continue
		}
		results = append(results, parseSmartctlDevice(name, stdout, stderr, err))
	}
	status, reason := aggregateDeviceStatuses(results)
	if truncated && status == "ok" {
		status, reason = "partial", "limit_reached"
	}
	return protocol.StorageSmartHealth{Status: status, Reason: reason, Devices: results}
}

func (collector *linuxCollector) executeSmartctl(ctx context.Context, device string) (string, string, error) {
	if collector.source.smartctl != nil {
		return collector.source.smartctl(ctx, device)
	}
	if collector.source.command != nil {
		output, err := collector.source.command(ctx, "smartctl", "-j", "-H", "-A", "-i", device)
		return output, "", err
	}
	return "", "", errors.New("smartctl runner unavailable")
}

func (collector *linuxCollector) discoverStorageDevices() ([]string, string, string, bool) {
	entries, err := collector.source.readDir("/sys/block")
	if err != nil {
		switch {
		case os.IsNotExist(err):
			return nil, "unsupported", "not_found", false
		case os.IsPermission(err):
			return nil, "no_access", "permission_denied", false
		default:
			return nil, "unknown", "io_error", false
		}
	}
	seen := make(map[string]bool)
	devices := make([]string, 0)
	for _, entry := range entries {
		name := entry.Name()
		if !physicalBlockDevice(name) || seen[name] {
			continue
		}
		seen[name] = true
		devices = append(devices, name)
	}
	sort.Strings(devices)
	truncated := false
	if len(devices) > protocol.StorageMaxDevices {
		devices = devices[:protocol.StorageMaxDevices]
		truncated = true
	}
	return devices, "", "", truncated
}

func physicalBlockDevice(name string) bool {
	for _, prefix := range []string{"sd", "hd", "vd", "xvd", "nvme"} {
		if strings.HasPrefix(name, prefix) {
			return true
		}
	}
	return false
}

func unsupportedSmartDevices(devices []string, reason string) protocol.StorageSmartHealth {
	result := make([]protocol.StorageDevice, 0, len(devices))
	for _, name := range devices {
		result = append(result, missingSmartDevice(name, "unsupported", reason))
	}
	return protocol.StorageSmartHealth{Status: "unsupported", Reason: reason, Devices: result}
}

func missingSmartDevice(name, status, reason string) protocol.StorageDevice {
	return protocol.StorageDevice{
		Device: name, Kind: "unknown", Model: "", Status: status, Reason: reason,
	}
}
