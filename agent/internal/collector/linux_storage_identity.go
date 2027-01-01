//go:build linux

package collector

import (
	"crypto/sha256"
	"encoding/hex"
	"regexp"
	"strings"
)

var nvmeNamespacePattern = regexp.MustCompile(`^(nvme\d+)(?:c\d+)?n\d+$`)

// stableStorageID derives a non-sensitive stable key from a hardware identity
// value. Raw serial numbers and WWIDs are never sent to the server.
func stableStorageID(namespace, value string) string {
	value = strings.TrimSpace(value)
	if value == "" {
		return ""
	}
	digest := sha256.Sum256([]byte(namespace + "\x00" + value))
	return hex.EncodeToString(digest[:16])
}

func nvmeControllerName(name string) (string, bool) {
	matches := nvmeNamespacePattern.FindStringSubmatch(name)
	if len(matches) != 2 {
		return "", false
	}
	return matches[1], true
}

func (collector *linuxCollector) mdArrayIdentity(name string) string {
	contents, err := collector.source.readFile("/sys/block/" + name + "/md/uuid")
	if err != nil {
		return ""
	}
	return stableStorageID("md", string(contents))
}

func (collector *linuxCollector) storageDeviceIdentity(name string) string {
	if controller, ok := nvmeControllerName(name); ok {
		// NVMe namespace-level wwids change whenever a namespace is removed or
		// re-enumerated. Prefer controller-level identity so alerts and history
		// survive namespace set changes.
		for _, path := range []string{
			"/sys/class/nvme/" + controller + "/serial",
			"/sys/class/nvme/" + controller + "/wwid",
		} {
			if value := collector.readIdentityFile(path); value != "" {
				return stableStorageID("disk", value)
			}
		}
		return ""
	}
	candidates := []string{
		"/sys/block/" + name + "/device/wwid",
		"/sys/block/" + name + "/wwid",
		"/sys/block/" + name + "/device/serial",
		"/sys/block/" + name + "/serial",
		"/sys/block/" + name + "/device/unique_id",
	}
	for _, path := range candidates {
		if value := collector.readIdentityFile(path); value != "" {
			return stableStorageID("disk", value)
		}
	}
	return ""
}

func (collector *linuxCollector) readIdentityFile(path string) string {
	contents, err := collector.source.readFile(path)
	if err != nil {
		return ""
	}
	return strings.TrimSpace(string(contents))
}
