//go:build linux

package collector

import (
	"context"
	"time"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

const (
	defaultStorageBudget = 15 * time.Second
	defaultSmartTimeout  = 4 * time.Second
)

// CollectStorageHealth gathers bounded mdstat and smartctl state. It is only
// invoked by the runner after the server advertises storage_health_v1.
func (collector *linuxCollector) CollectStorageHealth(ctx context.Context) *protocol.StorageHealth {
	collector.mu.Lock()
	defer collector.mu.Unlock()

	md := collector.collectMdRaid()
	smart := collector.collectSmart(ctx)
	return &protocol.StorageHealth{
		Status: aggregateStorageStatus(md.Status, smart.Status),
		MdRaid: md,
		Smart:  smart,
	}
}

func (collector *linuxCollector) smartBudget() time.Duration {
	if collector.source.storageBudget > 0 {
		return collector.source.storageBudget
	}
	return defaultStorageBudget
}

func (collector *linuxCollector) perDeviceSmartTimeout() time.Duration {
	if collector.source.smartTimeout > 0 {
		return collector.source.smartTimeout
	}
	return defaultSmartTimeout
}

func aggregateStorageStatus(statuses ...string) string {
	has := make(map[string]bool, len(statuses))
	for _, status := range statuses {
		has[status] = true
	}
	switch {
	case has["failed"]:
		return "failed"
	case has["degraded"]:
		return "degraded"
	case has["partial"]:
		return "partial"
	case has["no_access"]:
		return "no_access"
	case has["unknown"]:
		return "unknown"
	case has["unsupported"]:
		return "unsupported"
	case has["ok"]:
		return "ok"
	case has["not_present"]:
		return "not_present"
	default:
		return "unknown"
	}
}

func aggregateDeviceStatuses(devices []protocol.StorageDevice) (string, string) {
	if len(devices) == 0 {
		return "not_present", ""
	}
	counts := make(map[string]int)
	firstReason := make(map[string]string)
	for _, device := range devices {
		counts[device.Status]++
		if device.Reason != "" {
			if _, exists := firstReason[device.Status]; !exists {
				firstReason[device.Status] = device.Reason
			}
		}
	}
	switch {
	case counts["failed"] > 0:
		return "failed", firstReason["failed"]
	case counts["degraded"] > 0:
		return "degraded", firstReason["degraded"]
	case counts["healthy"] == len(devices):
		return "ok", ""
	case counts["no_access"] == len(devices):
		return "no_access", firstNonEmpty(firstReason["no_access"], "permission_denied")
	case counts["unsupported"] == len(devices):
		return "unsupported", firstNonEmpty(firstReason["unsupported"], "unsupported")
	case counts["unknown"] == len(devices):
		return "unknown", firstNonEmpty(firstReason["unknown"], "io_error")
	}
	for _, status := range []string{"no_access", "unsupported", "unknown"} {
		if reason := firstReason[status]; reason != "" {
			return "partial", reason
		}
	}
	return "partial", ""
}

func firstNonEmpty(values ...string) string {
	for _, value := range values {
		if value != "" {
			return value
		}
	}
	return ""
}
