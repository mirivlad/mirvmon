package protocol

import (
	"encoding/json"
	"errors"
	"math"
	"regexp"
)

var ErrInvalidStorageHealth = errors.New("invalid storage health")

const (
	StorageMaxArrays  = 64
	StorageMaxDevices = 64
	storageMaxBytes   = 32 * 1024
)

var (
	storageReasonPattern   = regexp.MustCompile(`^[a-z][a-z0-9_]{0,63}$`)
	storageArrayPattern    = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$`)
	storageDevicePattern   = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$`)
	storageIdentityPattern = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$`)
	storageLevelPattern    = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,15}$`)
)

var storageStatuses = map[string]bool{
	"ok": true, "degraded": true, "failed": true, "unknown": true,
	"unsupported": true, "no_access": true, "not_present": true, "partial": true,
}

var storageHealthStates = map[string]bool{
	"healthy": true, "degraded": true, "failed": true, "unknown": true,
}

var storageDeviceStates = map[string]bool{
	"healthy": true, "degraded": true, "failed": true,
	"unknown": true, "unsupported": true, "no_access": true,
}

var storageArrayStates = map[string]bool{
	"active": true, "inactive": true, "unknown": true,
}

var storageSyncActions = map[string]bool{
	"idle": true, "resync": true, "recovery": true, "reshape": true,
	"check": true, "repair": true, "unknown": true,
}

var storageDeviceKinds = map[string]bool{
	"sata": true, "sas": true, "nvme": true, "unknown": true,
}

// StorageHealth is the bounded storage-subsystem snapshot reported by new
// agents. Older agents omit the field entirely.
type StorageHealth struct {
	Status string             `json:"status"`
	MdRaid StorageMdHealth    `json:"md_raid"`
	Smart  StorageSmartHealth `json:"smart"`
}

// StorageMdHealth reports Linux software RAID arrays.
type StorageMdHealth struct {
	Status string         `json:"status"`
	Reason string         `json:"reason"`
	Arrays []StorageArray `json:"arrays"`
}

// StorageArray is one parsed /proc/mdstat array.
type StorageArray struct {
	Name          string   `json:"name"`
	ID            string   `json:"id,omitempty"`
	Level         string   `json:"level"`
	State         string   `json:"state"`
	Health        string   `json:"health"`
	DevicesTotal  int      `json:"devices_total"`
	DevicesActive int      `json:"devices_active"`
	DevicesFailed int      `json:"devices_failed"`
	DevicesSpare  int      `json:"devices_spare"`
	SyncAction    string   `json:"sync_action"`
	SyncProgress  *float64 `json:"sync_progress,omitempty"`
}

// StorageSmartHealth reports per-device SMART state.
type StorageSmartHealth struct {
	Status  string          `json:"status"`
	Reason  string          `json:"reason"`
	Devices []StorageDevice `json:"devices"`
}

// StorageDevice is one bounded SMART device entry.
type StorageDevice struct {
	Device               string `json:"device"`
	ID                   string `json:"id,omitempty"`
	Kind                 string `json:"kind"`
	Model                string `json:"model"`
	Status               string `json:"status"`
	Reason               string `json:"reason"`
	TemperatureC         *int   `json:"temperature_c,omitempty"`
	SmartStatusPassed    *bool  `json:"smart_status_passed,omitempty"`
	ReallocatedSectors   *int   `json:"reallocated_sectors,omitempty"`
	PendingSectors       *int   `json:"pending_sectors,omitempty"`
	UncorrectableSectors *int   `json:"uncorrectable_sectors,omitempty"`
	NvmeMediaErrors      *int   `json:"nvme_media_errors,omitempty"`
	NvmeCriticalWarning  *int   `json:"nvme_critical_warning,omitempty"`
	NvmePercentageUsed   *int   `json:"nvme_percentage_used,omitempty"`
}

func validateStorageHealth(value *StorageHealth) error {
	if value == nil {
		return nil
	}
	if !storageStatuses[value.Status] ||
		value.MdRaid.Arrays == nil || value.Smart.Devices == nil ||
		!validStorageCollector(value.MdRaid.Status, value.MdRaid.Reason) ||
		!validStorageCollector(value.Smart.Status, value.Smart.Reason) ||
		len(value.MdRaid.Arrays) > StorageMaxArrays ||
		len(value.Smart.Devices) > StorageMaxDevices {
		return ErrInvalidStorageHealth
	}
	for _, array := range value.MdRaid.Arrays {
		if !validStorageArray(array) {
			return ErrInvalidStorageHealth
		}
	}
	for _, device := range value.Smart.Devices {
		if !validStorageDevice(device) {
			return ErrInvalidStorageHealth
		}
	}
	encoded, err := json.Marshal(value)
	if err != nil || len(encoded) > storageMaxBytes {
		return ErrInvalidStorageHealth
	}
	return nil
}

func validStorageCollector(status, reason string) bool {
	if !storageStatuses[status] {
		return false
	}
	return reason == "" || storageReasonPattern.MatchString(reason)
}

func validStorageArray(array StorageArray) bool {
	if !storageArrayPattern.MatchString(array.Name) ||
		array.ID != "" && !storageIdentityPattern.MatchString(array.ID) ||
		!storageLevelPattern.MatchString(array.Level) ||
		!storageArrayStates[array.State] ||
		!storageHealthStates[array.Health] ||
		!storageSyncActions[array.SyncAction] ||
		array.DevicesTotal < 0 || array.DevicesTotal > 65535 ||
		array.DevicesActive < 0 || array.DevicesActive > 65535 ||
		array.DevicesFailed < 0 || array.DevicesFailed > 65535 ||
		array.DevicesSpare < 0 || array.DevicesSpare > 65535 ||
		array.SyncProgress != nil &&
			(math.IsNaN(*array.SyncProgress) || math.IsInf(*array.SyncProgress, 0) ||
				*array.SyncProgress < 0 || *array.SyncProgress > 100) {
		return false
	}
	return true
}

func validStorageDevice(device StorageDevice) bool {
	if !storageDevicePattern.MatchString(device.Device) ||
		device.ID != "" && !storageIdentityPattern.MatchString(device.ID) ||
		!storageDeviceKinds[device.Kind] ||
		!storageDeviceStates[device.Status] ||
		len(device.Model) > 128 ||
		device.Reason != "" && !storageReasonPattern.MatchString(device.Reason) {
		return false
	}
	if device.TemperatureC != nil && (*device.TemperatureC < -100 || *device.TemperatureC > 200) {
		return false
	}
	for _, counter := range []*int{
		device.ReallocatedSectors,
		device.PendingSectors,
		device.UncorrectableSectors,
		device.NvmeMediaErrors,
	} {
		if counter != nil && (*counter < 0 || *counter > 1000000000000) {
			return false
		}
	}
	if device.NvmeCriticalWarning != nil && (*device.NvmeCriticalWarning < 0 || *device.NvmeCriticalWarning > 65535) {
		return false
	}
	if device.NvmePercentageUsed != nil && (*device.NvmePercentageUsed < 0 || *device.NvmePercentageUsed > 65535) {
		return false
	}
	return true
}
