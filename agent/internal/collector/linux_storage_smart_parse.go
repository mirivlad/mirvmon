//go:build linux

package collector

import (
	"context"
	"encoding/json"
	"errors"
	"math"
	"os/exec"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

const (
	maxSmartCounter     = 1000000000000
	maxNvmeWearPercent  = 65535
	smartExitCommand    = 1 << 0
	smartExitOpenFailed = 1 << 1
	smartExitReadFailed = 1 << 2
	smartExitFailing    = 1 << 3
	smartExitPrefail    = 1 << 4
	smartExitPastFail   = 1 << 5
	smartExitErrorLog   = 1 << 6
	smartExitSelfTest   = 1 << 7
	smartExitInvalid    = -1
)

type smartctlOutput struct {
	ModelName     string `json:"model_name"`
	SerialNumber  string `json:"serial_number"`
	WorldWideName string `json:"world_wide_name"`
	LogicalUnitID string `json:"logical_unit_id"`
	SmartSupport  *struct {
		Available *bool `json:"available"`
		Enabled   *bool `json:"enabled"`
	} `json:"smart_support"`
	SmartStatus *struct {
		Passed    *bool `json:"passed"`
		Available *bool `json:"available"`
	} `json:"smart_status"`
	Temperature *struct {
		Current *float64 `json:"current"`
	} `json:"temperature"`
	Device   *smartDeviceInfo `json:"device"`
	Smartctl *struct {
		ExitStatus *int `json:"exit_status"`
		Messages   []struct {
			String   string `json:"string"`
			Severity string `json:"severity"`
		} `json:"messages"`
	} `json:"smartctl"`
	AtaSmartAttributes *struct {
		Table []struct {
			ID         int    `json:"id"`
			WhenFailed string `json:"when_failed"`
			Raw        struct {
				Value  *int64  `json:"value"`
				String *string `json:"string"`
			} `json:"raw"`
		} `json:"table"`
	} `json:"ata_smart_attributes"`
	Nvme *struct {
		CriticalWarning *int64 `json:"critical_warning"`
		Temperature     *int64 `json:"temperature"`
		PercentageUsed  *int64 `json:"percentage_used"`
		MediaErrors     *int64 `json:"media_errors"`
	} `json:"nvme_smart_health_information_log"`
	ScsiGrownDefectList *int64 `json:"scsi_grown_defect_list"`
	ScsiErrorCounterLog *struct {
		Read   *smartErrorCounter `json:"read"`
		Write  *smartErrorCounter `json:"write"`
		Verify *smartErrorCounter `json:"verify"`
	} `json:"scsi_error_counter_log"`
}

type smartDeviceInfo struct {
	Type     string `json:"type"`
	Protocol string `json:"protocol"`
}

type smartErrorCounter struct {
	UncorrectedErrors *int64 `json:"uncorrected_errors"`
}

func parseSmartctlDevice(name, stdout, stderr string, commandErr error) protocol.StorageDevice {
	device := missingSmartDevice(name, "unknown", "parse_error")
	text := strings.ToLower(stderr + " " + errorText(commandErr))
	if strings.TrimSpace(stdout) == "" {
		switch {
		case errors.Is(commandErr, context.DeadlineExceeded):
			device.Reason = "timeout"
		case containsAny(text, "permission denied", "operation not permitted", "must be root"):
			device.Status, device.Reason = "no_access", "permission_denied"
		case containsAny(text, "no such device", "not found"):
			device.Reason = "not_found"
		case commandErr != nil:
			device.Reason = "io_error"
		}
		return device
	}

	var output smartctlOutput
	if err := json.Unmarshal([]byte(stdout), &output); err != nil {
		if containsAny(text, "permission denied", "operation not permitted", "must be root") {
			device.Status, device.Reason = "no_access", "permission_denied"
			return device
		}
		device.Reason = "parse_error"
		return device
	}

	diagnostic := smartctlDiagnostic(output, stderr, commandErr)
	if output.SmartStatus == nil &&
		containsAny(diagnostic, "permission denied", "operation not permitted", "must be root") {
		device.Status, device.Reason = "no_access", "permission_denied"
		return device
	}

	device.Model = truncateUTF8(sanitizeModel(output.ModelName), 128)
	device.Kind = smartDeviceKind(name, output.Device)
	for _, identityValue := range []string{output.WorldWideName, output.SerialNumber, output.LogicalUnitID} {
		if id := stableStorageID("disk", identityValue); id != "" {
			device.ID = id
			break
		}
	}
	if output.SmartSupport != nil {
		if output.SmartSupport.Available != nil && !*output.SmartSupport.Available {
			device.Status, device.Reason = "unsupported", "smart_not_available"
			return device
		}
		if output.SmartSupport.Enabled != nil && !*output.SmartSupport.Enabled {
			device.Status, device.Reason = "unsupported", "smart_disabled"
			return device
		}
	}
	if output.SmartStatus != nil && output.SmartStatus.Available != nil && !*output.SmartStatus.Available {
		device.Status, device.Reason = "unsupported", "smart_not_available"
		return device
	}

	exitStatus := smartctlExitStatus(output, commandErr)
	var passed *bool
	if output.SmartStatus != nil && output.SmartStatus.Passed != nil {
		value := *output.SmartStatus.Passed
		passed = &value
		device.SmartStatusPassed = passed
	}
	if output.Temperature != nil && output.Temperature.Current != nil {
		device.TemperatureC = temperaturePointer(*output.Temperature.Current)
	}

	attributeFailure := false
	if output.AtaSmartAttributes != nil {
		for _, attribute := range output.AtaSmartAttributes.Table {
			if attribute.WhenFailed != "" && attribute.WhenFailed != "-" {
				attributeFailure = true
			}
			value, ok := smartAttributeValue(attribute.Raw.Value, attribute.Raw.String)
			if !ok {
				continue
			}
			switch attribute.ID {
			case 5:
				device.ReallocatedSectors = boundedCounter(value)
			case 197:
				device.PendingSectors = boundedCounter(value)
			case 198:
				device.UncorrectableSectors = boundedCounter(value)
			}
		}
	}

	if output.Nvme != nil {
		if output.Nvme.CriticalWarning != nil {
			device.NvmeCriticalWarning = boundedRange(*output.Nvme.CriticalWarning, 0, 65535)
		}
		if output.Nvme.PercentageUsed != nil && *output.Nvme.PercentageUsed >= 0 {
			device.NvmePercentageUsed = boundedRange(*output.Nvme.PercentageUsed, 0, maxNvmeWearPercent)
		}
		if output.Nvme.MediaErrors != nil {
			device.NvmeMediaErrors = boundedCounter(*output.Nvme.MediaErrors)
		}
		if device.TemperatureC == nil && output.Nvme.Temperature != nil {
			device.TemperatureC = temperaturePointer(float64(*output.Nvme.Temperature))
		}
	}

	if output.ScsiGrownDefectList != nil {
		device.ReallocatedSectors = boundedCounter(*output.ScsiGrownDefectList)
	}
	if output.ScsiErrorCounterLog != nil {
		var uncorrected int64
		for _, counter := range []*smartErrorCounter{
			output.ScsiErrorCounterLog.Read,
			output.ScsiErrorCounterLog.Write,
			output.ScsiErrorCounterLog.Verify,
		} {
			if counter != nil && counter.UncorrectedErrors != nil && *counter.UncorrectedErrors > 0 {
				uncorrected += *counter.UncorrectedErrors
			}
		}
		if uncorrected > 0 {
			device.UncorrectableSectors = boundedCounter(uncorrected)
		}
	}

	device.Status, device.Reason = classifySmartHealth(device, passed, attributeFailure, exitStatus)
	if device.Status == "unknown" && hasValidSmartExitStatus(exitStatus) && exitStatus&smartExitOpenFailed != 0 {
		switch {
		case containsAny(diagnostic, "permission denied", "operation not permitted", "must be root"):
			device.Status, device.Reason = "no_access", "permission_denied"
		case containsAny(diagnostic, "no such device", "not found"):
			device.Reason = "not_found"
		default:
			device.Reason = "io_error"
		}
	}
	return device
}

func smartctlExitStatus(output smartctlOutput, commandErr error) int {
	if output.Smartctl != nil && output.Smartctl.ExitStatus != nil {
		return validSmartExitStatus(*output.Smartctl.ExitStatus)
	}
	if commandErr == nil {
		return 0
	}
	var exitError *exec.ExitError
	if errors.As(commandErr, &exitError) {
		return validSmartExitStatus(exitError.ExitCode())
	}
	const prefix = "exit status "
	if strings.HasPrefix(commandErr.Error(), prefix) {
		if parsed, err := strconv.Atoi(strings.TrimPrefix(commandErr.Error(), prefix)); err == nil {
			return validSmartExitStatus(parsed)
		}
	}
	return smartExitReadFailed
}

func validSmartExitStatus(status int) int {
	if status < 0 || status > 255 {
		return smartExitInvalid
	}
	return status
}

func hasValidSmartExitStatus(status int) bool {
	return status >= 0 && status <= 255
}

func smartctlDiagnostic(output smartctlOutput, stderr string, commandErr error) string {
	parts := []string{strings.ToLower(stderr), strings.ToLower(errorText(commandErr))}
	if output.Smartctl != nil {
		for _, message := range output.Smartctl.Messages {
			parts = append(parts, strings.ToLower(message.String))
		}
	}
	return strings.Join(parts, " ")
}

func classifySmartHealth(
	device protocol.StorageDevice,
	passed *bool,
	attributeFailure bool,
	exitStatus int,
) (string, string) {
	validExit := hasValidSmartExitStatus(exitStatus)
	if passed != nil && !*passed {
		return "failed", "smart_status_failed"
	}
	if validExit && exitStatus&smartExitFailing != 0 {
		return "failed", "smart_status_failed"
	}
	if device.NvmeCriticalWarning != nil && *device.NvmeCriticalWarning > 0 {
		return "failed", "nvme_critical_warning"
	}
	if attributeFailure || positive(device.ReallocatedSectors) || positive(device.PendingSectors) ||
		positive(device.UncorrectableSectors) {
		return "degraded", "smart_attributes_warning"
	}
	if positive(device.NvmeMediaErrors) {
		return "degraded", "nvme_media_errors"
	}
	if device.NvmePercentageUsed != nil && *device.NvmePercentageUsed >= 90 {
		return "degraded", "nvme_wear"
	}
	if validExit {
		if exitStatus&smartExitPrefail != 0 {
			return "degraded", "smart_prefail_attribute"
		}
		if exitStatus&smartExitPastFail != 0 {
			return "degraded", "smart_past_failure"
		}
		if exitStatus&smartExitErrorLog != 0 {
			return "degraded", "smart_error_log"
		}
		if exitStatus&smartExitSelfTest != 0 {
			return "degraded", "smart_self_test_log"
		}
		if exitStatus&smartExitCommand != 0 {
			return "unknown", "parse_error"
		}
		if exitStatus&smartExitOpenFailed != 0 {
			return "unknown", "io_error"
		}
		if exitStatus&smartExitReadFailed != 0 {
			return "unknown", "smart_read_failed"
		}
	}
	if exitStatus == smartExitInvalid {
		return "unknown", "smartctl_invalid_exit"
	}
	if passed == nil {
		return "unknown", "smart_status_missing"
	}
	return "healthy", ""
}

func smartDeviceKind(name string, device *smartDeviceInfo) string {
	if device != nil {
		protocolLower := strings.ToLower(device.Protocol)
		typeLower := strings.ToLower(device.Type)
		switch {
		case strings.Contains(protocolLower, "nvme") || typeLower == "nvme":
			return "nvme"
		case strings.Contains(protocolLower, "sas") || typeLower == "scsi":
			return "sas"
		case strings.Contains(protocolLower, "ata") || typeLower == "sat" || typeLower == "ata":
			return "sata"
		}
	}
	if strings.HasPrefix(name, "nvme") {
		return "nvme"
	}
	return "unknown"
}

func smartAttributeValue(value *int64, text *string) (int64, bool) {
	if value != nil {
		return *value, *value >= 0
	}
	if text == nil {
		return 0, false
	}
	fields := strings.Fields(strings.TrimSpace(*text))
	if len(fields) == 0 {
		return 0, false
	}
	parsed, err := strconv.ParseInt(fields[0], 10, 64)
	if err != nil || parsed < 0 {
		return 0, false
	}
	return parsed, true
}

func temperaturePointer(value float64) *int {
	if math.IsNaN(value) || math.IsInf(value, 0) || value < -100 || value > 200 {
		return nil
	}
	rounded := int(math.Round(value))
	return &rounded
}

func boundedCounter(value int64) *int {
	if value < 0 {
		return nil
	}
	if value > maxSmartCounter {
		value = maxSmartCounter
	}
	converted := int(value)
	return &converted
}

func boundedRange(value int64, low, high int64) *int {
	if value < low {
		value = low
	}
	if value > high {
		value = high
	}
	converted := int(value)
	return &converted
}

func positive(value *int) bool {
	return value != nil && *value > 0
}

func containsAny(text string, needles ...string) bool {
	for _, needle := range needles {
		if strings.Contains(text, needle) {
			return true
		}
	}
	return false
}

func errorText(err error) string {
	if err == nil {
		return ""
	}
	return err.Error()
}

func sanitizeModel(value string) string {
	value = strings.Map(func(character rune) rune {
		if character < 0x20 || character == 0x7f {
			return ' '
		}
		return character
	}, value)
	return strings.TrimSpace(strings.Join(strings.Fields(value), " "))
}

func truncateUTF8(value string, maximum int) string {
	value = strings.ToValidUTF8(value, "")
	if len(value) <= maximum {
		return value
	}
	var builder strings.Builder
	for _, character := range value {
		size := utf8.RuneLen(character)
		if builder.Len()+size > maximum {
			break
		}
		builder.WriteRune(character)
	}
	return builder.String()
}
