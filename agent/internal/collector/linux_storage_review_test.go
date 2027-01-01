//go:build linux

package collector

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"strings"
	"testing"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

func TestStorageReviewTemperatureOnlyAndReadErrorAreNotHealthy(t *testing.T) {
	cases := []struct {
		name       string
		stdout     string
		device     string
		commandErr error
		reason     string
	}{
		{
			name:       "ATA temperature plus smartctl exit status 4",
			stdout:     `{"device":{"type":"sat","protocol":"ATA"},"temperature":{"current":35},"smartctl":{"exit_status":4,"messages":[{"string":"Read SMART Data failed","severity":"error"}]}}`,
			device:     "sda",
			commandErr: errors.New("exit status 4"),
			reason:     "smart_read_failed",
		},
		{
			name:   "SAS temperature only",
			stdout: `{"device":{"type":"scsi","protocol":"SAS"},"temperature":{"current":35}}`,
			device: "sda",
			reason: "smart_status_missing",
		},
		{
			name:   "ATA attributes without overall health status",
			stdout: `{"device":{"type":"sat","protocol":"ATA"},"temperature":{"current":35},"ata_smart_attributes":{"table":[{"id":5,"when_failed":"-","raw":{"value":0}},{"id":197,"when_failed":"-","raw":{"value":0}},{"id":198,"when_failed":"-","raw":{"value":0}}]}}`,
			device: "sda",
			reason: "smart_status_missing",
		},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			device := parseSmartctlDevice(testCase.device, testCase.stdout, "", testCase.commandErr)
			if device.Status == "healthy" {
				t.Fatalf("incomplete SMART telemetry was marked healthy: %#v", device)
			}
			if device.Status != "unknown" || device.Reason != testCase.reason {
				t.Fatalf("status=%q reason=%q, want unknown/%s", device.Status, device.Reason, testCase.reason)
			}
		})
	}
	readError := parseSmartctlDevice(
		"nvme0n1",
		`{"device":{"type":"nvme","protocol":"NVMe"},"temperature":{"current":35},"smartctl":{"exit_status":4}}`,
		"",
		nil,
	)
	if readError.Status != "unknown" || readError.Reason != "smart_read_failed" {
		t.Fatalf("exit status 4 must be explicit read failure, got %#v", readError)
	}
}

func TestStorageReviewHealthProofFailureAndWear(t *testing.T) {
	healthyATA := parseSmartctlDevice("sda", `{"device":{"type":"sat","protocol":"ATA"},"smart_status":{"passed":true},"smart_support":{"available":true,"enabled":true},"temperature":{"current":35},"ata_smart_attributes":{"table":[{"id":5,"when_failed":"-","raw":{"value":0}},{"id":197,"when_failed":"-","raw":{"value":0}},{"id":198,"when_failed":"-","raw":{"value":0}}]}}`, "", nil)
	healthySAS := parseSmartctlDevice("sdb", `{"device":{"type":"scsi","protocol":"SAS"},"smart_status":{"passed":true},"smart_support":{"available":true,"enabled":true},"temperature":{"current":37},"scsi_grown_defect_list":0}`, "", nil)
	healthyNVMe := parseSmartctlDevice("nvme0n1", `{"device":{"type":"nvme","protocol":"NVMe"},"smart_status":{"passed":true},"smart_support":{"available":true,"enabled":true},"temperature":{"current":40},"nvme_smart_health_information_log":{"critical_warning":0,"percentage_used":5,"media_errors":0}}`, "", nil)
	for name, device := range map[string]protocol.StorageDevice{
		"ATA": healthyATA, "SAS": healthySAS, "NVMe": healthyNVMe,
	} {
		if device.Status != "healthy" {
			t.Fatalf("%s valid healthy device rejected: %#v", name, device)
		}
	}

	failedStatus := parseSmartctlDevice("sda", `{"device":{"type":"sat","protocol":"ATA"},"smart_status":{"passed":false},"temperature":{"current":35}}`, "", errors.New("exit status 8"))
	if failedStatus.Status != "failed" || failedStatus.Reason != "smart_status_failed" {
		t.Fatalf("explicit SMART failure lost: %#v", failedStatus)
	}
	exitFailing := parseSmartctlDevice("sda", `{"device":{"type":"sat","protocol":"ATA"},"smart_status":{"passed":true},"smartctl":{"exit_status":8}}`, "", nil)
	if exitFailing.Status != "failed" || exitFailing.Reason != "smart_status_failed" {
		t.Fatalf("smartctl DISK FAILING bit must fail: %#v", exitFailing)
	}
	nvmeCritical := parseSmartctlDevice("nvme0n1", `{"device":{"type":"nvme","protocol":"NVMe"},"smart_status":{"passed":true},"nvme_smart_health_information_log":{"critical_warning":4,"percentage_used":10,"media_errors":0}}`, "", nil)
	if nvmeCritical.Status != "failed" || nvmeCritical.Reason != "nvme_critical_warning" {
		t.Fatalf("NVMe critical warning must fail: %#v", nvmeCritical)
	}
	exitDegraded := parseSmartctlDevice("sda", `{"device":{"type":"sat","protocol":"ATA"},"smart_status":{"passed":true},"smartctl":{"exit_status":16}}`, "", nil)
	if exitDegraded.Status != "degraded" || exitDegraded.Reason != "smart_prefail_attribute" {
		t.Fatalf("smartctl prefail bit must degrade: %#v", exitDegraded)
	}
	wear := parseSmartctlDevice("nvme0n1", `{"device":{"type":"nvme","protocol":"NVMe"},"smart_status":{"passed":true},"nvme_smart_health_information_log":{"critical_warning":0,"percentage_used":105,"media_errors":0},"smartctl":{"exit_status":0}}`, "", nil)
	if wear.Status != "degraded" || wear.Reason != "nvme_wear" ||
		wear.NvmePercentageUsed == nil || *wear.NvmePercentageUsed != 105 {
		t.Fatalf("wear above 100 must be preserved without clamping: %#v", wear)
	}
}

func TestStorageReviewStableIdentityAndNVMeControllerDedup(t *testing.T) {
	mdstat := "md0 : active raid1 sda1[0] sdb1[1]\n      100 blocks super 1.2 [2/2] [UU]\n"
	smart := `{"device":{"type":"sat","protocol":"ATA"},"smart_status":{"passed":true},"temperature":{"current":35},"model_name":"Disk A"}`
	source := storageFixtureSource(mdstat, []string{"sda", "loop0"}, func(string) (string, string, error) {
		return smart, "", nil
	})
	baseRead := source.readFile
	files := map[string]string{
		"/sys/block/md0/md/uuid":       "md-array-uuid-1",
		"/sys/block/sda/device/wwid":   "naa.5000diskA",
		"/sys/block/sda/device/serial": "DISK-A-SERIAL",
	}
	source.readFile = func(path string) ([]byte, error) {
		if value, ok := files[path]; ok {
			return []byte(value + "\n"), nil
		}
		return baseRead(path)
	}
	health := newLinuxCollector(source).CollectStorageHealth(context.Background())
	wantArrayID := stableStorageID("md", "md-array-uuid-1")
	wantDiskID := stableStorageID("disk", "naa.5000diskA")
	if len(health.MdRaid.Arrays) != 1 || health.MdRaid.Arrays[0].ID != wantArrayID {
		t.Fatalf("unexpected md identity: %#v", health.MdRaid.Arrays)
	}
	if len(health.Smart.Devices) != 1 || health.Smart.Devices[0].ID != wantDiskID {
		t.Fatalf("unexpected disk identity: %#v", health.Smart.Devices)
	}
	if strings.Contains(health.Smart.Devices[0].ID, "5000diskA") || strings.Contains(health.MdRaid.Arrays[0].ID, "uuid-1") {
		t.Fatalf("raw hardware identity leaked into stable id: %#v", health)
	}

	// Same MD array and physical disk after rename keep the same stable identities.
	renamed := storageFixtureSource(
		"md1 : active raid1 sdb1[0] sda1[1]\n      100 blocks super 1.2 [2/2] [UU]\n",
		[]string{"sdb"},
		func(string) (string, string, error) { return smart, "", nil },
	)
	baseReadRenamed := renamed.readFile
	renamed.readFile = func(path string) ([]byte, error) {
		switch path {
		case "/sys/block/md1/md/uuid":
			return []byte("md-array-uuid-1\n"), nil
		case "/sys/block/sdb/device/wwid":
			return []byte("naa.5000diskA\n"), nil
		default:
			return baseReadRenamed(path)
		}
	}
	renamedHealth := newLinuxCollector(renamed).CollectStorageHealth(context.Background())
	if renamedHealth.MdRaid.Arrays[0].ID != wantArrayID || renamedHealth.Smart.Devices[0].ID != wantDiskID {
		t.Fatalf("rename changed stable identity: %#v", renamedHealth)
	}

	// A replacement disk at the same kernel name must get a different id.
	replaced := storageFixtureSource("", []string{"sda"}, func(string) (string, string, error) {
		return smart, "", nil
	})
	baseReplacedRead := replaced.readFile
	replaced.readFile = func(path string) ([]byte, error) {
		if path == "/sys/block/sda/device/wwid" {
			return []byte("naa.5000diskB\n"), nil
		}
		return baseReplacedRead(path)
	}
	replacedHealth := newLinuxCollector(replaced).CollectStorageHealth(context.Background())
	if replacedHealth.Smart.Devices[0].ID == wantDiskID || replacedHealth.Smart.Devices[0].ID == "" {
		t.Fatalf("replacement disk reused old identity: %#v", replacedHealth.Smart.Devices[0])
	}
}

func TestStorageReviewNVMeNamespaceGroupingUsesControllerOnce(t *testing.T) {
	calls := make([]string, 0)
	nvmeJSON := `{"device":{"type":"nvme","protocol":"NVMe"},"smart_status":{"passed":true},"nvme_smart_health_information_log":{"critical_warning":0,"percentage_used":12,"media_errors":0}}`
	source := storageFixtureSource("", []string{"nvme0n2", "nvme1n1", "nvme0n1", "nvme0n1p1", "sda1", "loop0"}, func(device string) (string, string, error) {
		calls = append(calls, device)
		return nvmeJSON, "", nil
	})
	baseRead := source.readFile
	source.readFile = func(path string) ([]byte, error) {
		switch path {
		case "/sys/class/nvme/nvme0/serial":
			return []byte("CTRL-0-SERIAL\n"), nil
		case "/sys/class/nvme/nvme1/serial":
			return []byte("CTRL-1-SERIAL\n"), nil
		default:
			return baseRead(path)
		}
	}
	health := newLinuxCollector(source).CollectStorageHealth(context.Background())
	if len(calls) != 2 || calls[0] != "/dev/nvme0n1" || calls[1] != "/dev/nvme1n1" {
		t.Fatalf("NVMe namespaces were not deduplicated by controller: %v", calls)
	}
	if len(health.Smart.Devices) != 2 || health.Smart.Devices[0].Device != "nvme0n1" ||
		health.Smart.Devices[1].Device != "nvme1n1" {
		t.Fatalf("unexpected NVMe devices: %#v", health.Smart.Devices)
	}
	if health.Smart.Devices[0].ID != stableStorageID("disk", "CTRL-0-SERIAL") ||
		health.Smart.Devices[1].ID != stableStorageID("disk", "CTRL-1-SERIAL") {
		t.Fatalf("unexpected NVMe controller identities: %#v", health.Smart.Devices)
	}
}

func TestStorageReviewSmartctlSerialBecomesOpaqueStableIdentity(t *testing.T) {
	payload := func(serial string) string {
		return `{"device":{"type":"sat","protocol":"ATA"},"smart_status":{"passed":true},"serial_number":"` + serial + `"}`
	}
	first := parseSmartctlDevice("sda", payload("SERIAL-SECRET-1"), "", nil)
	renamed := parseSmartctlDevice("sdb", payload("SERIAL-SECRET-1"), "", nil)
	replaced := parseSmartctlDevice("sda", payload("SERIAL-SECRET-2"), "", nil)
	if first.ID == "" || first.ID != renamed.ID || first.ID == replaced.ID {
		t.Fatalf("serial identity was not stable/opaque: %#v %#v %#v", first, renamed, replaced)
	}
	encoded, err := json.Marshal(first)
	if err != nil {
		t.Fatal(err)
	}
	if bytes.Contains(encoded, []byte("SERIAL-SECRET-1")) {
		t.Fatalf("raw serial leaked into storage payload: %s", encoded)
	}
}

func TestStorageReviewUnsupportedDevicesKeepSysfsIdentity(t *testing.T) {
	source := storageFixtureSource("", []string{"sda"}, func(string) (string, string, error) {
		return "", "", errors.New("must not run")
	})
	source.lookPath = func(string) (string, error) { return "", errors.New("missing") }
	baseRead := source.readFile
	source.readFile = func(path string) ([]byte, error) {
		if path == "/sys/block/sda/device/wwid" {
			return []byte("naa.saved\n"), nil
		}
		if path == "/proc/mdstat" {
			return []byte(""), nil
		}
		return baseRead(path)
	}
	health := newLinuxCollector(source).CollectStorageHealth(context.Background())
	if health.Smart.Devices[0].Status != "unsupported" ||
		health.Smart.Devices[0].ID != stableStorageID("disk", "naa.saved") {
		t.Fatalf("unsupported device identity missing: %#v", health.Smart.Devices[0])
	}
}
