package update

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

type fakeServiceOperations struct {
	stops      int
	restarts   int
	ensures    int
	stopErr    error
	restartErr error
	ensureErr  error
	stopFn     func() error
	restartFn  func() error
	ensureFn   func() error
}

func (fake *fakeServiceOperations) operations() serviceOperations {
	return serviceOperations{
		stop: func() error {
			fake.stops++
			if fake.stopFn != nil {
				return fake.stopFn()
			}
			return fake.stopErr
		},
		restart: func() error {
			fake.restarts++
			if fake.restartFn != nil {
				return fake.restartFn()
			}
			return fake.restartErr
		},
		ensure: func() error {
			fake.ensures++
			if fake.ensureFn != nil {
				return fake.ensureFn()
			}
			return fake.ensureErr
		},
	}
}

func withPlatformService(t *testing.T, fake *fakeServiceOperations, run func()) {
	t.Helper()
	previous := platformService
	platformService = fake.operations()
	defer func() { platformService = previous }()
	run()
}

func TestApplyRecoversPreparedTransactionBeforeRequestAuthorizationAndStaged(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	writePreparedTransaction(t, installed, "old-good", "new-unconfirmed")
	fake := &fakeServiceOperations{}
	var err error
	withPlatformService(t, fake, func() {
		_, err = Apply(filepath.Join(directory, "missing-request.json"), installed, 0, nil)
	})
	if err == nil {
		t.Fatal("missing request did not fail")
	}
	assertFileContents(t, installed, "old-good")
	if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(installed)); readErr != nil || exists {
		t.Fatalf("journal after confirmed recovery: exists=%v err=%v", exists, readErr)
	}
	if fake.stops != 1 || fake.restarts != 1 {
		t.Fatalf("service stops=%d restarts=%d, want 1/1", fake.stops, fake.restarts)
	}
}

func TestApplyIndependentMissingStagedScenarioRecoversFirst(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	writePreparedTransaction(t, installed, "old-good", "new-unconfirmed")
	command := testCommand()
	requestPath := filepath.Join(directory, "update-request.json")
	payload, err := json.Marshal(command)
	if err != nil {
		t.Fatal(err)
	}
	writeTestFile(t, requestPath, string(payload), 0600)
	fake := &fakeServiceOperations{}
	withPlatformService(t, fake, func() {
		_, err = Apply(requestPath, installed, 0, &command)
	})
	if err == nil {
		t.Fatal("missing staged update did not fail")
	}
	assertFileContents(t, installed, "old-good")
	if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(installed)); readErr != nil || exists {
		t.Fatalf("journal after recovery: exists=%v err=%v", exists, readErr)
	}
}

func TestApplyRecoveryFailureKeepsJournalRequestAndStateUntilServiceStarts(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	writePreparedTransaction(t, installed, "old-good", "new-unconfirmed")
	command := testCommand()
	requestPath := filepath.Join(directory, "update-request.json")
	payload, _ := json.Marshal(command)
	writeTestFile(t, requestPath, string(payload), 0600)
	fake := &fakeServiceOperations{restartErr: errors.New("service start failed")}
	var err error
	withPlatformService(t, fake, func() {
		_, err = Apply(requestPath, installed, 0, &command)
	})
	if !errors.Is(err, ErrRecoveryPending) {
		t.Fatalf("err=%v", err)
	}
	assertFileContents(t, installed, "old-good")
	assertFileContents(t, requestPath, string(payload))
	if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(installed)); readErr != nil || !exists {
		t.Fatalf("journal must remain after failed service start: exists=%v err=%v", exists, readErr)
	}
	if _, statErr := os.Stat(NewStore(filepath.Join(directory, "queue.json")).Path()); !os.IsNotExist(statErr) {
		t.Fatalf("update state changed before recovery completed: %v", statErr)
	}
	fake.restartErr = nil
	withPlatformService(t, fake, func() {
		_, err = Apply(requestPath, installed, 0, &command)
	})
	if err == nil || errors.Is(err, ErrRecoveryPending) {
		t.Fatalf("retry error=%v", err)
	}
	if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(installed)); readErr != nil || exists {
		t.Fatalf("journal after service recovery: exists=%v err=%v", exists, readErr)
	}
	assertFileContents(t, installed, "old-good")
}

func TestRecoverInterruptedCommittedTargetEnsuresServiceWithoutRollback(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	writeTestFile(t, installed, "old-good", 0755)
	oldDigest, _ := fileSHA256(installed)
	writeTestFile(t, installed, "new-confirmed", 0755)
	newDigest, _ := fileSHA256(installed)
	writeTestFile(t, installed+".previous", "old-good", 0755)
	tx := replaceTransaction{
		Version: 1, State: replaceStateCommitted,
		PreviousSHA256: oldDigest, TargetSHA256: newDigest,
	}
	if err := writeReplaceTransaction(replaceTransactionPath(installed), tx); err != nil {
		t.Fatal(err)
	}
	fake := &fakeServiceOperations{stopErr: errors.New("must not call"), restartErr: errors.New("must not call")}
	withPlatformService(t, fake, func() {
		if err := RecoverInterrupted(installed); err != nil {
			t.Fatal(err)
		}
	})
	assertFileContents(t, installed, "new-confirmed")
	if _, exists, err := readReplaceTransaction(replaceTransactionPath(installed)); err != nil || exists {
		t.Fatalf("journal after committed cleanup: exists=%v err=%v", exists, err)
	}
	if fake.stops != 0 || fake.restarts != 0 || fake.ensures != 1 {
		t.Fatalf("service calls stops=%d restarts=%d ensures=%d", fake.stops, fake.restarts, fake.ensures)
	}
	fake.ensureErr = errors.New("service unavailable")
	if err := writeReplaceTransaction(replaceTransactionPath(installed), tx); err != nil {
		t.Fatal(err)
	}
	withPlatformService(t, fake, func() {
		err := RecoverInterrupted(installed)
		if !errors.Is(err, ErrRecoveryPending) {
			t.Fatalf("ensure failure err=%v", err)
		}
	})
	if _, exists, err := readReplaceTransaction(replaceTransactionPath(installed)); err != nil || !exists {
		t.Fatalf("journal removed without committed service confirmation: exists=%v err=%v", exists, err)
	}
}

func TestRecoverInterruptedLegacyMissingBackupRetriesServiceStart(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	writeTestFile(t, installed+".previous", "old-good", 0755)
	fake := &fakeServiceOperations{restartErr: errors.New("service start failed")}
	var err error
	withPlatformService(t, fake, func() {
		err = RecoverInterrupted(installed)
	})
	if !errors.Is(err, ErrRecoveryPending) {
		t.Fatalf("err=%v", err)
	}
	assertFileContents(t, installed, "old-good")
	if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(installed)); readErr != nil || !exists {
		t.Fatalf("legacy recovery journal must remain: exists=%v err=%v", exists, readErr)
	}
	fake.restartErr = nil
	withPlatformService(t, fake, func() {
		if err := RecoverInterrupted(installed); err != nil {
			t.Fatal(err)
		}
	})
	if _, exists, err := readReplaceTransaction(replaceTransactionPath(installed)); err != nil || exists {
		t.Fatalf("journal after legacy recovery: exists=%v err=%v", exists, err)
	}
	assertFileContents(t, installed, "old-good")
}

func TestEnsureRecoveryHelperInstallsAtomicallyAndRejectsSymlink(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	source := filepath.Join(directory, "trusted-source")
	writeTestFile(t, source, "trusted-helper-binary", 0755)
	if err := ensureRecoveryHelperFrom(installed, source); err != nil {
		t.Fatal(err)
	}
	helper := RecoveryHelperPath(installed)
	assertFileContents(t, helper, "trusted-helper-binary")
	if runtime.GOOS != "windows" {
		assertFileMode(t, helper, 0755)
	}
	if _, err := os.Stat(helper + ".tmp"); !os.IsNotExist(err) {
		t.Fatalf("temporary helper remains: %v", err)
	}

	linkDir := t.TempDir()
	linkInstalled := filepath.Join(linkDir, "agent")
	linkHelper := RecoveryHelperPath(linkInstalled)
	target := filepath.Join(linkDir, "target")
	writeTestFile(t, target, "attacker", 0755)
	if err := os.Symlink(target, linkHelper); err != nil {
		t.Skipf("symlink unavailable: %v", err)
	}
	if err := ensureRecoveryHelperFrom(linkInstalled, source); err == nil || !strings.Contains(err.Error(), "regular file") {
		t.Fatalf("symlink helper error=%v", err)
	}
	assertFileContents(t, target, "attacker")
}

func writePreparedTransaction(t *testing.T, installed, oldContents, newContents string) {
	t.Helper()
	backup := installed + ".previous"
	writeTestFile(t, backup, oldContents, 0755)
	oldDigest, err := fileSHA256(backup)
	if err != nil {
		t.Fatal(err)
	}
	writeTestFile(t, installed, newContents, 0755)
	newDigest, err := fileSHA256(installed)
	if err != nil {
		t.Fatal(err)
	}
	tx := replaceTransaction{
		Version: 1, State: replaceStatePrepared,
		PreviousSHA256: oldDigest, TargetSHA256: newDigest,
	}
	if err := writeReplaceTransaction(replaceTransactionPath(installed), tx); err != nil {
		t.Fatal(err)
	}
}

func TestRecoveryDoesNotRollbackActiveUpdaterReentrant(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "candidate")
	writeTestFile(t, installed, "old", 0755)
	writeTestFile(t, staged, "new", 0700)
	previousService := platformService
	noop := func() error { return nil }
	platformService = serviceOperations{stop: noop, restart: noop, ensure: noop}
	defer func() { platformService = previousService }()
	recoveryErr := error(nil)
	hooks := replaceHooks{point: func(point string) error {
		if point != "after-replace" {
			return nil
		}
		recoveryErr = RecoverInterrupted(installed)
		assertFileContents(t, installed, "new")
		return nil
	}}
	if err := replaceExecutableWithHooks(staged, installed, noop, noop, noop, noop, hooks); err != nil {
		t.Fatal(err)
	}
	if !errors.Is(recoveryErr, ErrUpdateLocked) {
		t.Fatalf("concurrent recovery error=%v, want ErrUpdateLocked", recoveryErr)
	}
	assertFileContents(t, installed, "new")
	assertFileMode(t, installed+".update-lock", 0600)
	// The lock is released after the transaction completes.
	if err := RecoverInterrupted(installed); err != nil {
		t.Fatalf("recovery after transaction release: %v", err)
	}
}

func TestRecoverInterruptedAmbiguousStopTimeout(t *testing.T) {
	for _, withRestartFailure := range []bool{false, true} {
		name := "restart-confirms-service"
		if withRestartFailure {
			name = "restart-failure-keeps-journal"
		}
		t.Run(name, func(t *testing.T) {
			directory := t.TempDir()
			installed := filepath.Join(directory, "agent")
			writePreparedTransaction(t, installed, "old-good", "new-unconfirmed")
			fake := &fakeServiceOperations{
				stopErr: errors.New("stop command timed out; outcome unknown"),
			}
			if withRestartFailure {
				fake.restartErr = errors.New("restart failed")
			}
			err := error(nil)
			withPlatformService(t, fake, func() {
				err = RecoverInterrupted(installed)
			})
			assertFileContents(t, installed, "old-good")
			if fake.stops != 1 || fake.restarts != 1 {
				t.Fatalf("service calls stops=%d restarts=%d", fake.stops, fake.restarts)
			}
			if withRestartFailure {
				if !errors.Is(err, ErrRecoveryPending) {
					t.Fatalf("err=%v", err)
				}
				if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(installed)); readErr != nil || !exists {
					t.Fatalf("journal lost on ambiguous stop/restart failure: exists=%v err=%v", exists, readErr)
				}
			} else {
				if err != nil {
					t.Fatalf("restart confirmation err=%v", err)
				}
				if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(installed)); readErr != nil || exists {
					t.Fatalf("journal after confirmed service recovery: exists=%v err=%v", exists, readErr)
				}
			}
		})
	}
}

func TestRecoverInterruptedAndEnsureServiceRestartsCrashedServiceWithoutJournal(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	writeTestFile(t, installed, "old-good", 0755)
	fake := &fakeServiceOperations{}
	withPlatformService(t, fake, func() {
		if err := RecoverInterruptedAndEnsureService(installed); err != nil {
			t.Fatal(err)
		}
	})
	if fake.ensures != 1 || fake.stops != 0 || fake.restarts != 0 {
		t.Fatalf("service calls stops=%d restarts=%d ensures=%d", fake.stops, fake.restarts, fake.ensures)
	}
	fake.ensureErr = errors.New("service restart failed")
	withPlatformService(t, fake, func() {
		if err := RecoverInterruptedAndEnsureService(installed); !errors.Is(err, ErrRecoveryPending) {
			t.Fatalf("err=%v", err)
		}
	})
}
