package config

import (
	"reflect"
	"testing"
)

func TestApplyRemoteControlsStorageHealthAndInterval(t *testing.T) {
	configuration := Config{
		APIURL: "https://monitor.example/api/v1/metrics", ConfigURL: "https://monitor.example/api/v1/agent/config",
		Token: validToken, QueuePath: "/var/lib/mirvmon-agent/queue.json",
		IntervalSeconds: 60, VerifyTLS: true, Enabled: true, QueueLimit: 1000,
		StoragePollInterval: defaultStorageInterval,
	}
	interval := 600
	updated, ok := ApplyRemote(configuration, Remote{
		StorageHealthV1: true, StoragePollInterval: &interval,
	})
	if !ok || !updated.StorageHealthEnabled || updated.StorageIntervalSeconds() != 600 {
		t.Fatalf("storage settings were not applied: %#v", updated)
	}
	disabled, ok := ApplyRemote(updated, Remote{})
	if !ok || disabled.StorageHealthEnabled {
		t.Fatalf("omitted storage flag did not disable collection: %#v", disabled)
	}
	for _, invalid := range []int{59, 86401} {
		bad := invalid
		rejected, ok := ApplyRemote(configuration, Remote{StorageHealthV1: true, StoragePollInterval: &bad})
		if ok || !reflect.DeepEqual(rejected, configuration) {
			t.Fatalf("invalid interval %d changed config: %#v", invalid, rejected)
		}
	}
	if configuration.StorageIntervalSeconds() != 300 {
		t.Fatalf("default interval = %d, want 300", configuration.StorageIntervalSeconds())
	}
}
