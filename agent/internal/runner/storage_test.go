package runner

import (
	"context"
	"encoding/json"
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/mirivlad/mirvmon/agent/internal/config"
	"github.com/mirivlad/mirvmon/agent/internal/protocol"
	"github.com/mirivlad/mirvmon/agent/internal/transport"
)

func (collector *recordingCollector) CollectStorageHealth(context.Context) *protocol.StorageHealth {
	collector.storageCalls++
	if collector.storageHealth != nil {
		return collector.storageHealth
	}
	return &protocol.StorageHealth{
		Status: "ok",
		MdRaid: protocol.StorageMdHealth{Status: "not_present", Arrays: []protocol.StorageArray{}},
		Smart:  protocol.StorageSmartHealth{Status: "not_present", Devices: []protocol.StorageDevice{}},
	}
}

func TestStorageHealthCommandIsGatedByServerFlagAndDeclaresCapability(t *testing.T) {
	queue := newRecordingQueue()
	api := &fakeAPI{outcome: transport.Retry}
	runner := newTestRunner(t, queue, api)

	if err := runner.Cycle(context.Background()); !errors.Is(err, ErrDeliveryPending) {
		t.Fatalf("got %v", err)
	}
	collector := runner.collector.(*recordingCollector)
	if collector.storageCalls != 0 {
		t.Fatalf("storage collector ran without server flag: %d", collector.storageCalls)
	}
	var legacy protocol.Envelope
	if err := json.Unmarshal(queue.items[0], &legacy); err != nil {
		t.Fatal(err)
	}
	if legacy.StorageHealth != nil {
		t.Fatalf("old server would receive unknown field: %#v", legacy.StorageHealth)
	}
	if !containsCapability(legacy.AgentCapabilities, "storage_health_v1") {
		t.Fatalf("storage capability missing: %#v", legacy.AgentCapabilities)
	}

	queue2 := newRecordingQueue()
	interval := 600
	api2 := &fakeAPI{outcome: transport.Retry, remote: config.Remote{
		StorageHealthV1: true, StoragePollInterval: &interval,
	}}
	runner2 := newTestRunner(t, queue2, api2)
	if err := runner2.Cycle(context.Background()); !errors.Is(err, ErrDeliveryPending) {
		t.Fatalf("got %v", err)
	}
	collector2 := runner2.collector.(*recordingCollector)
	if collector2.storageCalls != 1 || runner2.config.StorageIntervalSeconds() != 600 {
		t.Fatalf("storage collector calls=%d interval=%d", collector2.storageCalls, runner2.config.StorageIntervalSeconds())
	}
	var capable protocol.Envelope
	if err := json.Unmarshal(queue2.items[0], &capable); err != nil {
		t.Fatal(err)
	}
	if capable.StorageHealth == nil || capable.StorageHealth.Status != "ok" {
		t.Fatalf("storage health missing: %#v", capable.StorageHealth)
	}
}

func TestStorageHealthHasIndependentScheduleAndCanSendStorageOnlyEnvelope(t *testing.T) {
	now := time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC)
	queue := newRecordingQueue()
	interval := 60
	api := &fakeAPI{
		outcome: transport.Accepted,
		remote: config.Remote{
			StorageHealthV1: true, StoragePollInterval: &interval,
		},
	}
	runner := newTestRunner(t, queue, api)
	runner.now = func() time.Time { return now }
	runner.config.IntervalSeconds = 300

	if err := runner.Cycle(context.Background()); err != nil {
		t.Fatal(err)
	}
	collector := runner.collector.(*recordingCollector)
	if collector.calls != 1 || collector.storageCalls != 1 || queue.Len() != 0 {
		t.Fatalf("first cycle calls=%d storage=%d queue=%d", collector.calls, collector.storageCalls, queue.Len())
	}

	now = now.Add(61 * time.Second)
	if err := runner.Cycle(context.Background()); err != nil {
		t.Fatal(err)
	}
	if collector.calls != 1 || collector.storageCalls != 2 || len(api.sent) != 2 || queue.Len() != 0 {
		t.Fatalf("storage-only cycle calls=%d storage=%d sent=%d queue=%d", collector.calls, collector.storageCalls, len(api.sent), queue.Len())
	}
	raw := api.sent[1]
	if !strings.Contains(string(raw), `"storage_health"`) {
		t.Fatalf("storage field missing: %s", raw)
	}
	var envelope protocol.Envelope
	if err := json.Unmarshal(raw, &envelope); err != nil {
		t.Fatal(err)
	}
	if len(envelope.Metrics) != 0 || envelope.StorageHealth == nil {
		t.Fatalf("expected storage-only envelope: %#v", envelope)
	}
}

func containsCapability(capabilities []string, wanted string) bool {
	for _, capability := range capabilities {
		if capability == wanted {
			return true
		}
	}
	return false
}
