//go:build linux

package collector

import (
	"context"
	"errors"
	"os"
	"testing"
	"time"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

type fakeDirEntry string

func (entry fakeDirEntry) Name() string               { return string(entry) }
func (entry fakeDirEntry) IsDir() bool                { return false }
func (entry fakeDirEntry) Type() os.FileMode          { return 0 }
func (entry fakeDirEntry) Info() (os.FileInfo, error) { return nil, errors.New("unused") }

func storageFixtureSource(mdstat string, devices []string, smart func(string) (string, string, error)) linuxSource {
	return linuxSource{
		readFile: func(path string) ([]byte, error) {
			if path == "/proc/mdstat" {
				return []byte(mdstat), nil
			}
			return nil, os.ErrNotExist
		},
		readDir: func(path string) ([]os.DirEntry, error) {
			if path != "/sys/block" {
				return nil, os.ErrNotExist
			}
			entries := make([]os.DirEntry, 0, len(devices))
			for _, device := range devices {
				entries = append(entries, fakeDirEntry(device))
			}
			return entries, nil
		},
		lookPath: func(name string) (string, error) {
			if name == "smartctl" {
				return "/usr/sbin/smartctl", nil
			}
			return "", errors.New("not found")
		},
		smartctl: func(_ context.Context, device string) (string, string, error) {
			return smart(device)
		},
		storageBudget: time.Second,
		smartTimeout:  time.Second,
	}
}

func TestLinuxStorageHealthReportsHealthyAndDegradedRaidAndSmart(t *testing.T) {
	mdstat := "Personalities : [raid1] [raid5]\n" +
		"md0 : active raid1 sda1[0] sdb1[1]\n" +
		"      20954112 blocks super 1.2 [2/2] [UU]\n" +
		"      [=>...................]  resync =  8.5% (178/20954112) finish=1.2min speed=123K/sec\n\n" +
		"md1 : active raid5 sdc1[0] sdd1[1] sde1[2](F)\n" +
		"      100000 blocks super 1.2 level 5, 512k chunk [3/2] [UU_]\n\n" +
		"unused devices: <none>\n"
	ataHealthy := `{"model_name":"Disk A","smart_support":{"available":true,"enabled":true},"smart_status":{"passed":true},"temperature":{"current":35},"device":{"type":"sat","protocol":"ATA"},"ata_smart_attributes":{"table":[{"id":5,"when_failed":"-","raw":{"value":0}},{"id":197,"when_failed":"-","raw":{"value":0}},{"id":198,"when_failed":"-","raw":{"value":0}}]}}`
	ataDegraded := `{"model_name":"Disk B","smart_support":{"available":true,"enabled":true},"smart_status":{"passed":true},"temperature":{"current":41},"device":{"type":"sat","protocol":"ATA"},"ata_smart_attributes":{"table":[{"id":5,"when_failed":"-","raw":{"value":12}},{"id":197,"when_failed":"-","raw":{"value":2}},{"id":198,"when_failed":"-","raw":{"value":0}}]}}`
	nvmeHealthy := `{"model_name":"NVMe A","smart_support":{"available":true,"enabled":true},"smart_status":{"passed":true},"temperature":{"current":44},"device":{"type":"nvme","protocol":"NVMe"},"nvme_smart_health_information_log":{"critical_warning":0,"percentage_used":7,"media_errors":0,"temperature":44}}`
	source := storageFixtureSource(mdstat, []string{"sdb", "sda", "sda", "nvme0n1", "loop0", "md0"}, func(device string) (string, string, error) {
		switch device {
		case "/dev/sda":
			return ataHealthy, "", nil
		case "/dev/sdb":
			return ataDegraded, "", nil
		case "/dev/nvme0n1":
			return nvmeHealthy, "", nil
		default:
			return "", "unexpected", errors.New("unexpected device")
		}
	})
	collector := newLinuxCollector(source)
	health := collector.CollectStorageHealth(context.Background())

	if health.Status != "degraded" || health.MdRaid.Status != "degraded" || health.Smart.Status != "degraded" {
		t.Fatalf("unexpected aggregate: %#v", health)
	}
	if len(health.MdRaid.Arrays) != 2 || health.MdRaid.Arrays[0].Name != "md0" || health.MdRaid.Arrays[1].Name != "md1" {
		t.Fatalf("unexpected arrays: %#v", health.MdRaid.Arrays)
	}
	md0 := health.MdRaid.Arrays[0]
	if md0.Health != "healthy" || md0.DevicesTotal != 2 || md0.DevicesActive != 2 || md0.SyncAction != "resync" ||
		md0.SyncProgress == nil || *md0.SyncProgress != 8.5 {
		t.Fatalf("unexpected md0: %#v", md0)
	}
	md1 := health.MdRaid.Arrays[1]
	if md1.Health != "degraded" || md1.DevicesTotal != 3 || md1.DevicesActive != 2 || md1.DevicesFailed != 1 {
		t.Fatalf("unexpected md1: %#v", md1)
	}
	if len(health.Smart.Devices) != 3 || health.Smart.Devices[0].Device != "nvme0n1" ||
		health.Smart.Devices[1].Device != "sda" || health.Smart.Devices[2].Device != "sdb" {
		t.Fatalf("unexpected sorted deduplicated devices: %#v", health.Smart.Devices)
	}
	if health.Smart.Devices[0].Kind != "nvme" || health.Smart.Devices[0].Status != "healthy" ||
		health.Smart.Devices[0].NvmePercentageUsed == nil || *health.Smart.Devices[0].NvmePercentageUsed != 7 {
		t.Fatalf("unexpected NVMe: %#v", health.Smart.Devices[0])
	}
	sdb := health.Smart.Devices[2]
	if sdb.Status != "degraded" || sdb.Reason != "smart_attributes_warning" ||
		sdb.ReallocatedSectors == nil || *sdb.ReallocatedSectors != 12 ||
		sdb.PendingSectors == nil || *sdb.PendingSectors != 2 || sdb.TemperatureC == nil || *sdb.TemperatureC != 41 {
		t.Fatalf("unexpected degraded SATA: %#v", sdb)
	}
}

func TestLinuxStorageHealthDistinguishesUnsupportedAndNoAccess(t *testing.T) {
	missingMd := storageFixtureSource("", []string{"sda"}, func(string) (string, string, error) {
		return "", "", errors.New("must not run")
	})
	missingMd.readFile = func(string) ([]byte, error) { return nil, os.ErrNotExist }
	missingMd.lookPath = func(string) (string, error) { return "", errors.New("missing") }
	health := newLinuxCollector(missingMd).CollectStorageHealth(context.Background())
	if health.Status != "unsupported" || health.MdRaid.Status != "unsupported" ||
		health.MdRaid.Reason != "not_found" || health.Smart.Status != "unsupported" ||
		health.Smart.Reason != "smartctl_missing" {
		t.Fatalf("unexpected unsupported health: %#v", health)
	}
	if len(health.Smart.Devices) != 1 || health.Smart.Devices[0].Status != "unsupported" ||
		health.Smart.Devices[0].Reason != "smartctl_missing" {
		t.Fatalf("unsupported device was not explicit: %#v", health.Smart.Devices)
	}

	noAccess := storageFixtureSource("", []string{"sda"}, func(string) (string, string, error) {
		return "", "smartctl: Permission denied", errors.New("exit status 2")
	})
	noAccess.readFile = func(string) ([]byte, error) { return nil, os.ErrPermission }
	health = newLinuxCollector(noAccess).CollectStorageHealth(context.Background())
	if health.Status != "no_access" || health.MdRaid.Status != "no_access" ||
		health.MdRaid.Reason != "permission_denied" || health.Smart.Status != "no_access" ||
		health.Smart.Reason != "permission_denied" {
		t.Fatalf("unexpected no_access health: %#v", health)
	}
	if health.Smart.Devices[0].Status != "no_access" || health.Smart.Devices[0].Reason != "permission_denied" {
		t.Fatalf("permission failure was not explicit: %#v", health.Smart.Devices[0])
	}

	jsonPermission := storageFixtureSource("", []string{"sda"}, func(string) (string, string, error) {
		return `{"smartctl":{"exit_status":2,"messages":[{"string":"Smartctl open device: /dev/sda failed: Permission denied","severity":"error"}]}}`, "", errors.New("exit status 2")
	})
	health = newLinuxCollector(jsonPermission).CollectStorageHealth(context.Background())
	if health.Smart.Devices[0].Status != "no_access" ||
		health.Smart.Devices[0].Reason != "permission_denied" {
		t.Fatalf("JSON permission failure was not explicit: %#v", health.Smart.Devices[0])
	}
}

func TestLinuxStorageHealthParsesNvmeAndSasFailures(t *testing.T) {
	nvmeFailed := `{"model_name":"NVMe Bad","smart_support":{"available":true,"enabled":true},"smart_status":{"passed":false},"temperature":{"current":55},"device":{"type":"nvme","protocol":"NVMe"},"nvme_smart_health_information_log":{"critical_warning":4,"percentage_used":95,"media_errors":3}}`
	nvmeWear := `{"model_name":"NVMe Worn","smart_support":{"available":true,"enabled":true},"smart_status":{"passed":true},"temperature":{"current":45},"device":{"type":"nvme","protocol":"NVMe"},"nvme_smart_health_information_log":{"critical_warning":0,"percentage_used":92,"media_errors":0}}`
	sasDegraded := `{"model_name":"SAS Disk","smart_support":{"available":true,"enabled":true},"smart_status":{"passed":true},"temperature":{"current":38},"device":{"type":"scsi","protocol":"SAS"},"scsi_grown_defect_list":2,"scsi_error_counter_log":{"read":{"uncorrected_errors":3},"write":{"uncorrected_errors":1}}}`
	source := storageFixtureSource("", []string{"nvme0n1", "nvme1n1", "sda"}, func(device string) (string, string, error) {
		switch device {
		case "/dev/nvme0n1":
			return nvmeFailed, "", errors.New("exit status 8")
		case "/dev/nvme1n1":
			return nvmeWear, "", nil
		case "/dev/sda":
			return sasDegraded, "", nil
		default:
			return "", "", errors.New("unexpected")
		}
	})
	health := newLinuxCollector(source).CollectStorageHealth(context.Background())
	if health.MdRaid.Status != "not_present" || health.Smart.Status != "failed" || health.Status != "failed" {
		t.Fatalf("unexpected aggregate: %#v", health)
	}
	byName := map[string]protocol.StorageDevice{}
	for _, device := range health.Smart.Devices {
		byName[device.Device] = device
	}
	if byName["nvme0n1"].Status != "failed" || byName["nvme0n1"].Reason != "smart_status_failed" ||
		byName["nvme0n1"].NvmeCriticalWarning == nil || *byName["nvme0n1"].NvmeCriticalWarning != 4 ||
		byName["nvme0n1"].NvmeMediaErrors == nil || *byName["nvme0n1"].NvmeMediaErrors != 3 {
		t.Fatalf("unexpected failed NVMe: %#v", byName["nvme0n1"])
	}
	if byName["nvme1n1"].Status != "degraded" || byName["nvme1n1"].Reason != "nvme_wear" {
		t.Fatalf("unexpected worn NVMe: %#v", byName["nvme1n1"])
	}
	if byName["sda"].Kind != "sas" || byName["sda"].Status != "degraded" ||
		byName["sda"].ReallocatedSectors == nil || *byName["sda"].ReallocatedSectors != 2 ||
		byName["sda"].UncorrectableSectors == nil || *byName["sda"].UncorrectableSectors != 4 {
		t.Fatalf("unexpected SAS disk: %#v", byName["sda"])
	}
}

func TestLinuxStorageHealthBoundsPollingTime(t *testing.T) {
	source := storageFixtureSource("", []string{"sda", "sdb"}, func(string) (string, string, error) {
		return "", "", errors.New("unused")
	})
	source.smartTimeout = 20 * time.Millisecond
	source.storageBudget = 25 * time.Millisecond
	source.smartctl = func(ctx context.Context, _ string) (string, string, error) {
		<-ctx.Done()
		return "", "", ctx.Err()
	}
	started := time.Now()
	health := newLinuxCollector(source).CollectStorageHealth(context.Background())
	if elapsed := time.Since(started); elapsed > 500*time.Millisecond {
		t.Fatalf("storage collection exceeded bounded budget: %s", elapsed)
	}
	if len(health.Smart.Devices) != 2 {
		t.Fatalf("unexpected devices: %#v", health.Smart.Devices)
	}
	for _, device := range health.Smart.Devices {
		if device.Status != "unknown" || (device.Reason != "timeout" && device.Reason != "budget_exhausted") {
			t.Fatalf("unexpected timeout device: %#v", device)
		}
	}
	if health.Smart.Status != "unknown" || health.Status != "unknown" {
		t.Fatalf("timeout must not be healthy: %#v", health)
	}
}
