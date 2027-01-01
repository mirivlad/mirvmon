//go:build windows

package collector

import (
	"context"

	"github.com/mirivlad/mirvmon/agent/internal/protocol"
)

// CollectStorageHealth reports an explicit unsupported status instead of
// pretending that absent Linux md/SMART data is healthy.
func (collector *windowsCollector) CollectStorageHealth(context.Context) *protocol.StorageHealth {
	const reason = "unsupported_platform"
	return &protocol.StorageHealth{
		Status: "unsupported",
		MdRaid: protocol.StorageMdHealth{
			Status: "unsupported", Reason: reason, Arrays: []protocol.StorageArray{},
		},
		Smart: protocol.StorageSmartHealth{
			Status: "unsupported", Reason: reason, Devices: []protocol.StorageDevice{},
		},
	}
}
