package update

import (
	"errors"
	"fmt"
	"path/filepath"
	"sync"
	"time"
)

// ErrUpdateLocked means another updater or recovery process owns the installed
// path transaction lock, or the same process attempted a reentrant transaction.
var ErrUpdateLocked = errors.New("update transaction is locked")

const (
	updateLockWaitTimeout  = 2 * time.Second
	updateLockPollInterval = 20 * time.Millisecond
)

var processUpdateLocks = struct {
	sync.Mutex
	active map[string]struct{}
}{active: make(map[string]struct{})}

func updateLockPath(installed string) string {
	path := filepath.Clean(installed + ".update-lock")
	if absolute, err := filepath.Abs(path); err == nil {
		return absolute
	}
	return path
}

func acquireUpdateLock(installed string) (func(), error) {
	path := updateLockPath(installed)
	processUpdateLocks.Lock()
	if _, held := processUpdateLocks.active[path]; held {
		processUpdateLocks.Unlock()
		return nil, fmt.Errorf("%w: already held by this process", ErrUpdateLocked)
	}
	processUpdateLocks.active[path] = struct{}{}
	processUpdateLocks.Unlock()
	releaseReservation := func() {
		processUpdateLocks.Lock()
		delete(processUpdateLocks.active, path)
		processUpdateLocks.Unlock()
	}
	deadline := time.Now().Add(updateLockWaitTimeout)
	var handle *updateLockHandle
	for {
		candidate, locked, err := tryLockUpdateFile(path)
		if err != nil {
			releaseReservation()
			return nil, fmt.Errorf("lock update transaction: %w", err)
		}
		if locked {
			handle = candidate
			break
		}
		if !time.Now().Before(deadline) {
			releaseReservation()
			return nil, fmt.Errorf("%w: timeout waiting for another updater", ErrUpdateLocked)
		}
		time.Sleep(updateLockPollInterval)
	}
	var once sync.Once
	return func() {
		once.Do(func() {
			if handle != nil {
				_ = handle.unlock()
			}
			releaseReservation()
		})
	}, nil
}
