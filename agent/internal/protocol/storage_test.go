package protocol

import (
	"bytes"
	"encoding/json"
	"errors"
	"strings"
	"testing"
	"time"
)

func validStorageHealth() *StorageHealth {
	progress := 8.5
	temperature := 35
	passed := true
	zero := 0
	return &StorageHealth{
		Status: "degraded",
		MdRaid: StorageMdHealth{
			Status: "degraded", Reason: "",
			Arrays: []StorageArray{{
				Name: "md0", Level: "raid1", State: "active", Health: "degraded",
				DevicesTotal: 2, DevicesActive: 1, DevicesFailed: 1, DevicesSpare: 0,
				SyncAction: "recovery", SyncProgress: &progress,
			}},
		},
		Smart: StorageSmartHealth{
			Status: "degraded", Reason: "",
			Devices: []StorageDevice{{
				Device: "sda", Kind: "sata", Model: "Disk A", Status: "degraded",
				Reason: "smart_attributes_warning", TemperatureC: &temperature,
				SmartStatusPassed: &passed, ReallocatedSectors: &zero,
			}},
		},
	}
}

func TestNewEnvelopeAcceptsStorageOnlySnapshotAndKeepsOldShape(t *testing.T) {
	measurement := Measurement{
		OSVersion:     "Debian 13",
		Metrics:       map[string]float64{},
		StorageHealth: validStorageHealth(),
	}
	envelope, err := NewEnvelope(
		testToken, "0.10.0", "linux-amd64", []string{"storage_health_v1"},
		measurement, time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC),
		"018f47a2-8e4c-7d0a-8d8b-45de8fd746a1",
	)
	if err != nil {
		t.Fatal(err)
	}
	encoded, err := json.Marshal(envelope)
	if err != nil {
		t.Fatal(err)
	}
	if !bytes.Contains(encoded, []byte(`"storage_health":{"status":"degraded"`)) {
		t.Fatalf("storage health missing: %s", encoded)
	}
	if !bytes.Contains(encoded, []byte(`"sync_action":"recovery"`)) {
		t.Fatalf("array details missing: %s", encoded)
	}

	legacy := Measurement{OSVersion: "Debian 12", Metrics: map[string]float64{"cpu_load": 1}}
	legacyEnvelope, err := NewEnvelope(
		testToken, "0.10.0", "linux-amd64", nil, legacy,
		time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC),
		"018f47a2-8e4c-7d0a-8d8b-45de8fd746a2",
	)
	if err != nil {
		t.Fatal(err)
	}
	legacyEncoded, _ := json.Marshal(legacyEnvelope)
	if bytes.Contains(legacyEncoded, []byte("storage_health")) {
		t.Fatalf("absent storage health must stay omitted: %s", legacyEncoded)
	}

	measurement.Metrics = map[string]float64{}
	measurement.StorageHealth = nil
	measurement.ProbeResults = nil
	if _, err := NewEnvelope(
		testToken, "0.10.0", "linux-amd64", nil, measurement,
		time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC),
		"018f47a2-8e4c-7d0a-8d8b-45de8fd746a3",
	); !errors.Is(err, ErrInvalidMetrics) {
		t.Fatalf("empty envelope got %v, want ErrInvalidMetrics", err)
	}
}

func TestNewEnvelopeRejectsInvalidStorageHealth(t *testing.T) {
	cases := map[string]func(*StorageHealth){
		"bad aggregate status": func(value *StorageHealth) { value.Status = "healthy" },
		"bad reason":           func(value *StorageHealth) { value.MdRaid.Reason = "Permission Denied!" },
		"bad array level":      func(value *StorageHealth) { value.MdRaid.Arrays[0].Level = "RAID ONE" },
		"bad sync progress": func(value *StorageHealth) {
			progress := 101.0
			value.MdRaid.Arrays[0].SyncProgress = &progress
		},
		"bad device status": func(value *StorageHealth) { value.Smart.Devices[0].Status = "ok" },
		"bad temperature": func(value *StorageHealth) {
			value.Smart.Devices[0].TemperatureC = intPointer(300)
		},
		"model too long": func(value *StorageHealth) {
			value.Smart.Devices[0].Model = strings.Repeat("x", 129)
		},
	}
	for name, mutate := range cases {
		t.Run(name, func(t *testing.T) {
			health := validStorageHealth()
			mutate(health)
			measurement := Measurement{
				OSVersion: "Debian 13", Metrics: map[string]float64{"cpu_load": 1},
				StorageHealth: health,
			}
			if _, err := NewEnvelope(
				testToken, "0.10.0", "linux-amd64", nil, measurement,
				time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC),
				"018f47a2-8e4c-7d0a-8d8b-45de8fd746a1",
			); !errors.Is(err, ErrInvalidStorageHealth) {
				t.Fatalf("got %v, want ErrInvalidStorageHealth", err)
			}
		})
	}
}

func TestStorageHealthAcceptsStableIdsAndRawWearAndRejectsInvalidValues(t *testing.T) {
	health := validStorageHealth()
	health.MdRaid.Arrays[0].ID = "abcdef0123456789abcdef0123456789"
	health.Smart.Devices[0].Kind = "nvme"
	health.Smart.Devices[0].ID = strings.Repeat("a", 32)
	wear := 105
	health.Smart.Devices[0].NvmePercentageUsed = &wear
	measurement := Measurement{
		OSVersion: "Debian 13", Metrics: map[string]float64{"cpu_load": 1},
		StorageHealth: health,
	}
	if _, err := NewEnvelope(
		testToken, "0.10.0", "linux-amd64", nil, measurement,
		time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC),
		"018f47a2-8e4c-7d0a-8d8b-45de8fd746a1",
	); err != nil {
		t.Fatal(err)
	}

	badId := validStorageHealth()
	badId.Smart.Devices[0].ID = "bad identity!"
	if _, err := NewEnvelope(
		testToken, "0.10.0", "linux-amd64", nil,
		Measurement{OSVersion: "Debian 13", Metrics: map[string]float64{"cpu_load": 1}, StorageHealth: badId},
		time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC),
		"018f47a2-8e4c-7d0a-8d8b-45de8fd746a1",
	); !errors.Is(err, ErrInvalidStorageHealth) {
		t.Fatalf("invalid identity got %v", err)
	}

	badWear := validStorageHealth()
	tooHigh := 65536
	badWear.Smart.Devices[0].NvmePercentageUsed = &tooHigh
	if _, err := NewEnvelope(
		testToken, "0.10.0", "linux-amd64", nil,
		Measurement{OSVersion: "Debian 13", Metrics: map[string]float64{"cpu_load": 1}, StorageHealth: badWear},
		time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC),
		"018f47a2-8e4c-7d0a-8d8b-45de8fd746a1",
	); !errors.Is(err, ErrInvalidStorageHealth) {
		t.Fatalf("invalid wear got %v", err)
	}
}

func intPointer(value int) *int { return &value }
