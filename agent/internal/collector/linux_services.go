//go:build linux

package collector

import (
	"context"
	"os/exec"
	"regexp"
	"sort"
	"strings"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

var sysVStatusLine = regexp.MustCompile(`^\s*\[\s*([+\-?])\s*\]\s+(.+?)\s*$`)

func (collector *linuxCollector) collectServices(context context.Context) []protocol.ServiceState {
	if contents, err := collector.source.readFile("/proc/1/comm"); err == nil && strings.TrimSpace(string(contents)) == "systemd" {
		if services, err := collector.systemdServices(context); err == nil {
			return services
		}
	}
	if services, err := collector.sysVServices(context); err == nil && len(services) > 0 {
		return services
	}
	return nil
}

type systemdServiceRecord struct {
	name   string
	values map[string]string
}

var systemdServiceProperties = []string{
	"--property=Id",
	"--property=LoadState",
	"--property=ActiveState",
	"--property=SubState",
	"--property=Type",
	"--property=Result",
	"--property=ExecMainCode",
	"--property=ExecMainStatus",
	"--property=UnitFileState",
	"--property=TriggeredBy",
	"--property=Triggers",
}

var systemdActivatorProperties = []string{
	"--property=Id",
	"--property=LoadState",
	"--property=ActiveState",
	"--property=SubState",
	"--property=UnitFileState",
	"--property=Result",
	"--property=Triggers",
}

func (collector *linuxCollector) systemdServices(context context.Context) ([]protocol.ServiceState, error) {
	arguments := append([]string{"show", "--type=service", "--all", "--no-pager"}, systemdServiceProperties...)
	output, err := collector.source.command(context, "systemctl", arguments...)
	if err != nil {
		return nil, err
	}
	records := parseSystemdShow(output)
	services := make([]systemdServiceRecord, 0, len(records))
	serviceNames := make(map[string]bool, len(records))
	for _, values := range records {
		name := serviceName(values["Id"])
		if name == "" {
			continue
		}
		services = append(services, systemdServiceRecord{name: name, values: values})
		serviceNames[name] = true
	}

	activatedByService := make(map[string][]string)
	for _, service := range services {
		for _, rawName := range strings.Fields(service.values["TriggeredBy"]) {
			name := serviceName(rawName)
			if name != "" {
				activatedByService[service.name] = appendUnique(activatedByService[service.name], name)
			}
		}
	}

	activatorUnits := make(map[string]map[string]string)
	for _, unitType := range []string{"socket", "timer", "path"} {
		arguments := append([]string{"show", "--type=" + unitType, "--all", "--no-pager"}, systemdActivatorProperties...)
		output, err := collector.source.command(context, "systemctl", arguments...)
		if err != nil {
			continue
		}
		for _, values := range parseSystemdShow(output) {
			name := serviceName(values["Id"])
			if name == "" {
				continue
			}
			activatorUnits[name] = values
			for _, rawName := range strings.Fields(values["Triggers"]) {
				triggered := serviceName(rawName)
				if serviceNames[triggered] {
					activatedByService[triggered] = appendUnique(activatedByService[triggered], name)
				}
			}
		}
	}

	missing := make([]string, 0)
	seenMissing := make(map[string]bool)
	for _, service := range services {
		for _, name := range activatedByService[service.name] {
			if _, ok := activatorUnits[name]; !ok && !seenMissing[name] {
				seenMissing[name] = true
				missing = append(missing, name)
			}
		}
	}
	sort.Strings(missing)
	for start := 0; start < len(missing); start += 50 {
		end := start + 50
		if end > len(missing) {
			end = len(missing)
		}
		arguments := append([]string{"show", "--no-pager"}, systemdActivatorProperties...)
		arguments = append(arguments, missing[start:end]...)
		output, err := collector.source.command(context, "systemctl", arguments...)
		if err != nil {
			for _, name := range missing[start:end] {
				activatorUnits[name] = map[string]string{
					"LoadState": "unknown", "ActiveState": "unknown", "SubState": "unknown",
				}
			}
			continue
		}
		for _, values := range parseSystemdShow(output) {
			name := serviceName(values["Id"])
			if name != "" {
				activatorUnits[name] = values
			}
		}
	}

	result := make([]protocol.ServiceState, 0, len(services))
	for _, service := range services {
		values := service.values
		active := truncateString(values["ActiveState"], 50)
		result = append(result, protocol.ServiceState{
			Name:        service.name,
			Status:      normalizeServiceStatus(active),
			LoadState:   truncateString(values["LoadState"], 50),
			ActiveState: active,
			SubState:    truncateString(values["SubState"], 50),
			Systemd:     buildSystemdState(values, activatedByService[service.name], activatorUnits),
		})
	}
	return sortedServices(result), nil
}

func buildSystemdState(
	values map[string]string,
	activatorNames []string,
	activatorUnits map[string]map[string]string,
) *protocol.SystemdState {
	triggeredBy := make([]string, 0, len(values["TriggeredBy"]))
	for _, rawName := range strings.Fields(values["TriggeredBy"]) {
		name := serviceName(rawName)
		if name != "" && !containsString(triggeredBy, name) {
			triggeredBy = append(triggeredBy, name)
		}
	}
	sort.Strings(triggeredBy)
	if len(triggeredBy) > 16 {
		triggeredBy = triggeredBy[:16]
	}

	names := append([]string(nil), activatorNames...)
	sort.Strings(names)
	if len(names) > 16 {
		names = names[:16]
	}
	activators := make([]protocol.SystemdActivator, 0, len(names))
	for _, name := range names {
		unit, ok := activatorUnits[name]
		if !ok {
			unit = map[string]string{"LoadState": "not-found", "ActiveState": "unknown", "SubState": "unknown"}
		}
		activators = append(activators, protocol.SystemdActivator{
			Name:          name,
			LoadState:     truncateString(unit["LoadState"], 50),
			ActiveState:   truncateString(unit["ActiveState"], 50),
			SubState:      truncateString(unit["SubState"], 50),
			UnitFileState: truncateString(unit["UnitFileState"], 50),
			Result:        truncateString(unit["Result"], 50),
		})
	}

	return &protocol.SystemdState{
		UnitType:       truncateString(values["Type"], 50),
		Result:         truncateString(values["Result"], 50),
		ExecMainCode:   truncateString(values["ExecMainCode"], 50),
		ExecMainStatus: truncateString(values["ExecMainStatus"], 50),
		UnitFileState:  truncateString(values["UnitFileState"], 50),
		TriggeredBy:    triggeredBy,
		Activators:     activators,
	}
}

func parseSystemdShow(output string) []map[string]string {
	records := make([]map[string]string, 0)
	var current map[string]string
	for _, line := range strings.Split(strings.TrimSpace(output), "\n") {
		if strings.TrimSpace(line) == "" {
			if current != nil {
				records = append(records, current)
				current = nil
			}
			continue
		}
		key, value, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		if current == nil {
			current = make(map[string]string)
		}
		current[key] = value
	}
	if current != nil {
		records = append(records, current)
	}
	return records
}

func appendUnique(values []string, value string) []string {
	if containsString(values, value) {
		return values
	}
	return append(values, value)
}

func containsString(values []string, value string) bool {
	for _, existing := range values {
		if existing == value {
			return true
		}
	}
	return false
}

func (collector *linuxCollector) sysVServices(context context.Context) ([]protocol.ServiceState, error) {
	output, serviceErr := collector.source.command(context, "service", "--status-all")
	services := parseSysVServiceStatus(output)
	if len(services) > 0 {
		return services, nil
	}
	output, chkconfigErr := collector.source.command(context, "chkconfig", "--list")
	services = parseChkconfig(output)
	if len(services) > 0 {
		return services, nil
	}
	if chkconfigErr != nil {
		return nil, chkconfigErr
	}
	return nil, serviceErr
}

func parseSysVServiceStatus(output string) []protocol.ServiceState {
	services := make([]protocol.ServiceState, 0)
	for _, line := range strings.Split(output, "\n") {
		matches := sysVStatusLine.FindStringSubmatch(line)
		if len(matches) != 3 {
			continue
		}
		name := serviceName(matches[2])
		if name == "" {
			continue
		}
		status, active := "unknown", "unknown"
		switch matches[1] {
		case "+":
			status, active = "running", "active"
		case "-":
			status, active = "stopped", "inactive"
		}
		services = append(services, protocol.ServiceState{
			Name: name, Status: status, LoadState: "sysv", ActiveState: active, SubState: "unknown",
		})
	}
	return sortedServices(services)
}

func parseChkconfig(output string) []protocol.ServiceState {
	services := make([]protocol.ServiceState, 0)
	for _, line := range strings.Split(output, "\n") {
		fields := strings.Fields(line)
		if len(fields) == 0 {
			continue
		}
		name := serviceName(fields[0])
		if name == "" {
			continue
		}
		running := false
		for _, field := range fields[1:] {
			if strings.HasSuffix(field, ":on") {
				running = true
				break
			}
		}
		status, active := "stopped", "inactive"
		if running {
			status, active = "running", "active"
		}
		services = append(services, protocol.ServiceState{
			Name: name, Status: status, LoadState: "sysv", ActiveState: active, SubState: "unknown",
		})
	}
	return sortedServices(services)
}

func runCommand(context context.Context, name string, arguments ...string) (string, error) {
	output, err := exec.CommandContext(context, name, arguments...).Output()
	return string(output), err
}

func normalizeServiceStatus(active string) string {
	switch active {
	case "active":
		return "running"
	case "inactive", "failed", "deactivating":
		return "stopped"
	default:
		return "unknown"
	}
}

func sortedServices(services []protocol.ServiceState) []protocol.ServiceState {
	sort.Slice(services, func(left, right int) bool { return services[left].Name < services[right].Name })
	if len(services) > 500 {
		return services[:500]
	}
	return services
}
