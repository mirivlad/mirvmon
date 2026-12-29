//go:build linux

package collector

import (
	"context"
	"strings"
	"testing"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

func TestSystemdCollectionIncludesActivationMetadata(t *testing.T) {
	source := linuxSource{
		command: func(_ context.Context, name string, arguments ...string) (string, error) {
			if name != "systemctl" {
				t.Fatalf("unexpected command: %s", name)
			}
			joined := strings.Join(arguments, " ")
			switch {
			case strings.Contains(joined, "--type=service"):
				return strings.Join([]string{
					"Id=backuphub-remote.service",
					"LoadState=loaded",
					"ActiveState=inactive",
					"SubState=dead",
					"Type=oneshot",
					"Result=success",
					"ExecMainCode=1",
					"ExecMainStatus=0",
					"UnitFileState=static",
					"TriggeredBy=backuphub-remote.socket",
					"Triggers=",
					"",
					"Id=backuphub-storage.service",
					"LoadState=loaded",
					"ActiveState=inactive",
					"SubState=dead",
					"Type=oneshot",
					"Result=success",
					"ExecMainCode=1",
					"ExecMainStatus=0",
					"UnitFileState=static",
					"TriggeredBy=backuphub-storage.socket",
					"Triggers=",
					"",
					"Id=timer-job.service",
					"LoadState=loaded",
					"ActiveState=inactive",
					"SubState=dead",
					"Type=oneshot",
					"Result=success",
					"ExecMainCode=1",
					"ExecMainStatus=0",
					"UnitFileState=static",
					"TriggeredBy=timer-job.timer path-job.path",
					"Triggers=",
					"",
					"Id=missing-activator.service",
					"LoadState=loaded",
					"ActiveState=inactive",
					"SubState=dead",
					"Type=oneshot",
					"Result=success",
					"ExecMainCode=1",
					"ExecMainStatus=0",
					"UnitFileState=static",
					"TriggeredBy=ghost.socket",
					"Triggers=",
					"",
				}, "\n"), nil
			case strings.Contains(joined, "--type=socket"):
				return strings.Join([]string{
					"Id=backuphub-remote.socket",
					"LoadState=loaded",
					"ActiveState=active",
					"SubState=listening",
					"UnitFileState=enabled",
					"Result=success",
					"Triggers=backuphub-remote.service",
					"",
					"Id=backuphub-storage.socket",
					"LoadState=loaded",
					"ActiveState=inactive",
					"SubState=dead",
					"UnitFileState=disabled",
					"Result=success",
					"Triggers=backuphub-storage.service",
					"",
				}, "\n"), nil
			case strings.Contains(joined, "--type=timer"):
				return "Id=timer-job.timer\nLoadState=loaded\nActiveState=active\nSubState=waiting\nUnitFileState=enabled\nResult=success\nTriggers=timer-job.service\n", nil
			case strings.Contains(joined, "--type=path"):
				return "Id=path-job.path\nLoadState=loaded\nActiveState=active\nSubState=waiting\nUnitFileState=enabled\nResult=success\nTriggers=timer-job.service\n", nil
			case strings.Contains(joined, "ghost.socket"):
				return "Id=ghost.socket\nLoadState=not-found\nActiveState=inactive\nSubState=dead\nUnitFileState=\nResult=\nTriggers=\n", nil
			default:
				return "", nil
			}
		},
	}

	collector := newLinuxCollector(source)
	services, err := collector.systemdServices(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if len(services) != 4 {
		t.Fatalf("services=%#v", services)
	}
	byName := make(map[string]protocol.ServiceState, len(services))
	for _, service := range services {
		byName[service.Name] = service
	}

	remote := byName["backuphub-remote.service"]
	if remote.Systemd == nil || remote.Systemd.UnitType != "oneshot" || remote.Systemd.Result != "success" ||
		remote.Systemd.ExecMainCode != "1" || remote.Systemd.ExecMainStatus != "0" ||
		len(remote.Systemd.TriggeredBy) != 1 || remote.Systemd.TriggeredBy[0] != "backuphub-remote.socket" ||
		len(remote.Systemd.Activators) != 1 || remote.Systemd.Activators[0].ActiveState != "active" ||
		remote.Systemd.Activators[0].SubState != "listening" || remote.Systemd.Activators[0].UnitFileState != "enabled" {
		t.Fatalf("unexpected remote metadata: %#v", remote)
	}

	disabled := byName["backuphub-storage.service"]
	if disabled.Systemd == nil || len(disabled.Systemd.Activators) != 1 ||
		disabled.Systemd.Activators[0].UnitFileState != "disabled" {
		t.Fatalf("unexpected storage metadata: %#v", disabled)
	}

	multiple := byName["timer-job.service"]
	if multiple.Systemd == nil || len(multiple.Systemd.Activators) != 2 ||
		multiple.Systemd.Activators[0].Name != "path-job.path" ||
		multiple.Systemd.Activators[1].Name != "timer-job.timer" {
		t.Fatalf("unexpected multiple activators: %#v", multiple)
	}

	missing := byName["missing-activator.service"]
	if missing.Systemd == nil || len(missing.Systemd.Activators) != 1 ||
		missing.Systemd.Activators[0].Name != "ghost.socket" ||
		missing.Systemd.Activators[0].LoadState != "not-found" {
		t.Fatalf("unexpected missing activator: %#v", missing)
	}
}

func TestWithoutServiceMetadataStripsOnlySystemd(t *testing.T) {
	services := []protocol.ServiceState{{
		Name: "backup.service", Status: "stopped", ActiveState: "inactive",
		Systemd: &protocol.SystemdState{Result: "success"},
	}}
	stripped := withoutServiceMetadata(services)
	if stripped[0].Systemd != nil || stripped[0].Name != "backup.service" {
		t.Fatalf("stripped=%#v", stripped)
	}
	if services[0].Systemd == nil {
		t.Fatal("original service metadata was mutated")
	}
}
