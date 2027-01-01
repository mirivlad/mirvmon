//go:build linux

package collector

import (
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

var (
	mdHeaderPattern = regexp.MustCompile(`^(md[^\s:]*)\s*:\s*(.*)$`)
	mdCountPattern  = regexp.MustCompile(`\[(\d+)/(\d+)\]`)
	mdMarksPattern  = regexp.MustCompile(`\[([U_]+)\]`)
	mdMemberPattern = regexp.MustCompile(`\[(\d+)\]`)
	mdSyncPattern   = regexp.MustCompile(`(resync|recovery|reshape|check|repair)\s*=\s*([0-9]+(?:\.[0-9]+)?)%`)
	mdLevelPattern  = regexp.MustCompile(`^(raid[0-9]+|linear|multipath|container)$`)
)

func (collector *linuxCollector) collectMdRaid() protocol.StorageMdHealth {
	contents, err := collector.source.readFile("/proc/mdstat")
	if err != nil {
		status, reason := "unknown", "io_error"
		switch {
		case os.IsNotExist(err):
			status, reason = "unsupported", "not_found"
		case os.IsPermission(err):
			status, reason = "no_access", "permission_denied"
		}
		return protocol.StorageMdHealth{Status: status, Reason: reason, Arrays: []protocol.StorageArray{}}
	}

	arrays := parseMdstat(string(contents))
	for index := range arrays {
		arrays[index].ID = collector.mdArrayIdentity(arrays[index].Name)
	}
	status := "ok"
	reason := ""
	if len(arrays) == 0 {
		status = "not_present"
	}
	if len(arrays) > protocol.StorageMaxArrays {
		arrays = arrays[:protocol.StorageMaxArrays]
		status, reason = "partial", "limit_reached"
	}
	for _, array := range arrays {
		switch array.Health {
		case "failed":
			status = "failed"
		case "degraded":
			if status != "failed" {
				status = "degraded"
			}
		case "unknown":
			if status == "ok" || status == "partial" {
				status, reason = "unknown", "parse_error"
			}
		}
	}
	if status == "ok" && reason == "limit_reached" {
		status = "partial"
	}
	return protocol.StorageMdHealth{Status: status, Reason: reason, Arrays: arrays}
}

func parseMdstat(contents string) []protocol.StorageArray {
	arrays := make([]protocol.StorageArray, 0)
	var currentName, currentHeader string
	var detail strings.Builder
	flush := func() {
		if currentName == "" {
			return
		}
		arrays = append(arrays, parseMdArray(currentName, currentHeader, detail.String()))
		currentName, currentHeader, detail = "", "", strings.Builder{}
	}
	for _, line := range strings.Split(contents, "\n") {
		if matches := mdHeaderPattern.FindStringSubmatch(strings.TrimSpace(line)); len(matches) == 3 {
			flush()
			currentName, currentHeader = matches[1], matches[2]
			continue
		}
		if currentName != "" && len(line) > 0 && (line[0] == ' ' || line[0] == '\t') {
			detail.WriteString(line)
			detail.WriteByte('\n')
		}
	}
	flush()
	sort.Slice(arrays, func(left, right int) bool { return arrays[left].Name < arrays[right].Name })
	return arrays
}

func parseMdArray(name, header, detail string) protocol.StorageArray {
	block := header + "\n" + detail
	tokens := strings.Fields(header)
	state := "unknown"
	level := "unknown"
	for index, token := range tokens {
		if index == 0 {
			switch token {
			case "active", "clean":
				state = "active"
			case "inactive":
				state = "inactive"
			}
		}
		if mdLevelPattern.MatchString(token) {
			level = token
		}
	}

	total, active, failed, parsedCounts := 0, 0, 0, false
	if matches := mdCountPattern.FindStringSubmatch(block); len(matches) == 3 {
		total, _ = strconv.Atoi(matches[1])
		active, _ = strconv.Atoi(matches[2])
		failed = total - active
		parsedCounts = true
	} else if members := mdMemberPattern.FindAllStringSubmatch(block, -1); len(members) > 0 {
		total = len(members)
		active = total
		parsedCounts = true
	}
	if matches := mdMarksPattern.FindStringSubmatch(block); len(matches) == 2 {
		marks := matches[1]
		markActive := strings.Count(marks, "U")
		markFailed := strings.Count(marks, "_")
		if parsedCounts {
			if markFailed > failed {
				failed = markFailed
			}
		} else {
			total = len(marks)
			active = markActive
			failed = markFailed
			parsedCounts = total > 0
		}
	}
	if count := strings.Count(block, "(F)"); count > failed {
		failed = count
	}
	spares := strings.Count(block, "(S)")
	if failed > total && total > 0 {
		failed = total
	}

	syncAction := "idle"
	var syncProgress *float64
	if matches := mdSyncPattern.FindStringSubmatch(block); len(matches) == 3 {
		syncAction = matches[1]
		if value, err := strconv.ParseFloat(matches[2], 64); err == nil && value >= 0 && value <= 100 {
			syncProgress = &value
		}
	}

	health := "unknown"
	switch {
	case !parsedCounts || total == 0:
		health = "unknown"
	case state == "inactive" || active == 0:
		health = "failed"
	case active < total || failed > 0:
		health = "degraded"
	case state == "active":
		health = "healthy"
	}

	return protocol.StorageArray{
		Name:          name,
		Level:         level,
		State:         state,
		Health:        health,
		DevicesTotal:  total,
		DevicesActive: active,
		DevicesFailed: failed,
		DevicesSpare:  spares,
		SyncAction:    syncAction,
		SyncProgress:  syncProgress,
	}
}
