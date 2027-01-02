package update

import (
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestReplaceExecutableReportsPreviousServiceFailureAfterFileRestore(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "staged")
	writeTestFile(t, installed, "old", 0755)
	writeTestFile(t, staged, "new", 0700)
	confirmErr := errors.New("target unhealthy")
	serviceErr := errors.New("previous service failed to start")
	restarts := 0
	err := replaceExecutable(staged, installed, nil, func() error {
		restarts++
		if restarts == 1 {
			return nil
		}
		return serviceErr
	}, func() error { return confirmErr }, nil)
	if !errors.Is(err, confirmErr) || !errors.Is(err, serviceErr) {
		t.Fatalf("err=%v", err)
	}
	if !errors.Is(err, ErrRecoveryPending) || !strings.Contains(err.Error(), "restart previous agent service") {
		t.Fatalf("error does not identify pending service restart failure: %v", err)
	}
	assertFileContents(t, installed, "old")
	assertFileContents(t, installed+".previous", "old")
	if restarts != 2 {
		t.Fatalf("restarts=%d want=2", restarts)
	}
	if _, exists, err := readReplaceTransaction(replaceTransactionPath(installed)); err != nil || !exists {
		t.Fatalf("journal must remain until old service starts: exists=%v err=%v", exists, err)
	}
	fake := &fakeServiceOperations{}
	withPlatformService(t, fake, func() {
		if err := RecoverInterrupted(installed); err != nil {
			t.Fatalf("recovery retry failed: %v", err)
		}
	})
	if fake.stops != 1 || fake.restarts != 1 {
		t.Fatalf("recovery service calls stops=%d restarts=%d, want 1/1", fake.stops, fake.restarts)
	}
	if _, err := os.Stat(replaceTransactionPath(installed)); !os.IsNotExist(err) {
		t.Fatalf("transaction remains after confirmed service recovery: %v", err)
	}
	assertFileContents(t, installed, "old")
}

func TestReplaceExecutableRollbackStopAndRestartErrorsAreJoined(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "staged")
	writeTestFile(t, installed, "old", 0755)
	writeTestFile(t, staged, "new", 0700)
	confirmErr := errors.New("target unhealthy")
	stopErr := errors.New("stop target failed")
	err := replaceExecutable(staged, installed, func() error { return nil }, func() error { return nil },
		func() error { return confirmErr }, func() error { return stopErr })
	if !errors.Is(err, confirmErr) || !errors.Is(err, stopErr) {
		t.Fatalf("err=%v", err)
	}
	assertFileContents(t, installed, "old")
}

func TestReplaceExecutableDoesNotHideFileRestoreFailure(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "staged")
	backup := installed + ".previous"
	writeTestFile(t, installed, "old", 0755)
	writeTestFile(t, staged, "new", 0700)
	confirmErr := errors.New("target unhealthy")
	restarts := 0
	hook := func(name string) error {
		if name == "before-restore-file" {
			if err := os.WriteFile(backup, []byte("corrupt"), 0755); err != nil {
				t.Fatal(err)
			}
		}
		return nil
	}
	err := replaceExecutableWithHooks(staged, installed,
		func() error { return nil },
		func() error { restarts++; return nil },
		func() error { return confirmErr },
		func() error { return nil },
		replaceHooks{point: hook})
	if !errors.Is(err, confirmErr) || !strings.Contains(err.Error(), "restore previous agent file") {
		t.Fatalf("err=%v", err)
	}
	if restarts != 1 {
		t.Fatalf("restarts=%d, restart must not be attempted after failed file restore", restarts)
	}
	assertFileContents(t, installed, "new")
	if _, exists, err := readReplaceTransaction(replaceTransactionPath(installed)); err != nil || !exists {
		t.Fatalf("transaction marker: exists=%v err=%v", exists, err)
	}
}

func TestReplaceExecutableRecoversLegacyMissingInstalledFromBackup(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	backup := installed + ".previous"
	missingStaged := filepath.Join(directory, "missing-staged")
	writeTestFile(t, backup, "old", 0755)
	stops, restarts := 0, 0
	err := replaceExecutable(missingStaged, installed, func() error {
		stops++
		return nil
	}, func() error {
		restarts++
		return nil
	}, nil, nil)
	if err == nil {
		t.Fatal("missing staged update unexpectedly succeeded")
	}
	if stops != 1 || restarts != 1 {
		t.Fatalf("stops=%d restarts=%d want=1/1", stops, restarts)
	}
	assertFileContents(t, installed, "old")
	assertFileContents(t, backup, "old")
	if _, err := os.Stat(replaceTransactionPath(installed)); !os.IsNotExist(err) {
		t.Fatalf("transaction remains: %v", err)
	}
}

func TestReplaceExecutableReplacesStalePreviousWithoutMarker(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "staged")
	writeTestFile(t, installed, "current", 0755)
	writeTestFile(t, installed+".previous", "older", 0755)
	writeTestFile(t, staged, "new", 0700)
	if err := replaceExecutable(staged, installed, func() error { return nil },
		func() error { return nil }, nil, nil); err != nil {
		t.Fatal(err)
	}
	assertFileContents(t, installed, "new")
	assertFileContents(t, installed+".previous", "current")
	if _, err := os.Stat(replaceTransactionPath(installed)); !os.IsNotExist(err) {
		t.Fatalf("transaction remains: %v", err)
	}
}

func TestReplaceExecutableRollsBackWhenReplaceReportsErrorAfterRename(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "staged")
	writeTestFile(t, installed, "old", 0755)
	writeTestFile(t, staged, "new", 0700)
	installedCalls := 0
	replaceFile := func(source, destination string) error {
		if destination == installed {
			installedCalls++
			if installedCalls == 1 {
				if err := platformReplaceFile(source, destination); err != nil {
					return err
				}
				return errors.New("directory sync failed")
			}
		}
		return platformReplaceFile(source, destination)
	}
	restarts := 0
	err := replaceExecutableWithHooks(staged, installed, nil, func() error {
		restarts++
		return nil
	}, nil, nil, replaceHooks{replaceFile: replaceFile})
	if err == nil || !strings.Contains(err.Error(), "directory sync failed") {
		t.Fatalf("err=%v", err)
	}
	assertFileContents(t, installed, "old")
	if restarts != 1 {
		t.Fatalf("restarts=%d want=1", restarts)
	}
	if _, err := os.Stat(replaceTransactionPath(installed)); !os.IsNotExist(err) {
		t.Fatalf("transaction remains: %v", err)
	}
}

func TestReplaceExecutableReplaceFailureBeforeRenameRestartsInstalled(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "staged")
	writeTestFile(t, installed, "old", 0755)
	writeTestFile(t, staged, "new", 0700)
	replaceFile := func(source, destination string) error {
		if destination == installed {
			return errors.New("rename failed")
		}
		return platformReplaceFile(source, destination)
	}
	restarts := 0
	err := replaceExecutableWithHooks(staged, installed, nil, func() error {
		restarts++
		return nil
	}, nil, nil, replaceHooks{replaceFile: replaceFile})
	if err == nil || !strings.Contains(err.Error(), "rename failed") {
		t.Fatalf("err=%v", err)
	}
	assertFileContents(t, installed, "old")
	assertFileContents(t, staged, "new")
	if restarts != 1 {
		t.Fatalf("restarts=%d want=1", restarts)
	}
	if _, err := os.Stat(replaceTransactionPath(installed)); !os.IsNotExist(err) {
		t.Fatalf("transaction remains: %v", err)
	}
}

func TestReplaceExecutableRejectsCorruptTransaction(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "staged")
	writeTestFile(t, installed, "old", 0755)
	writeTestFile(t, staged, "new", 0700)
	txPath := replaceTransactionPath(installed)
	writeTestFile(t, txPath, "{not-json", 0600)
	stops, restarts := 0, 0
	err := replaceExecutable(staged, installed, func() error {
		stops++
		return nil
	}, func() error {
		restarts++
		return nil
	}, nil, nil)
	if err == nil || !strings.Contains(err.Error(), "read update transaction") {
		t.Fatalf("err=%v", err)
	}
	if stops != 0 || restarts != 0 {
		t.Fatalf("stops=%d restarts=%d, corrupt transaction must not touch service", stops, restarts)
	}
	assertFileContents(t, installed, "old")
	assertFileContents(t, staged, "new")
	assertFileContents(t, txPath, "{not-json")
}

func TestReplaceExecutableRejectsCorruptRecoveryBackup(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	writeTestFile(t, installed, "old", 0755)
	oldDigest, err := fileSHA256(installed)
	if err != nil {
		t.Fatal(err)
	}
	writeTestFile(t, installed, "new", 0755)
	newDigest, err := fileSHA256(installed)
	if err != nil {
		t.Fatal(err)
	}
	writeTestFile(t, installed+".previous", "wrong", 0755)
	tx := replaceTransaction{
		Version: 1, State: replaceStatePrepared,
		PreviousSHA256: oldDigest, TargetSHA256: newDigest,
	}
	if err := writeReplaceTransaction(replaceTransactionPath(installed), tx); err != nil {
		t.Fatal(err)
	}
	err = replaceExecutable(filepath.Join(directory, "missing"), installed,
		func() error { return nil }, func() error { return nil }, nil, nil)
	if err == nil || !errors.Is(err, ErrRecoveryPending) || !strings.Contains(err.Error(), "verify previous backup") {
		t.Fatalf("err=%v", err)
	}
	assertFileContents(t, installed, "new")
	if _, exists, err := readReplaceTransaction(replaceTransactionPath(installed)); err != nil || !exists {
		t.Fatalf("transaction marker: exists=%v err=%v", exists, err)
	}
}
