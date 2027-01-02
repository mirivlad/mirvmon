package update

import (
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"testing"
)

func TestReplaceExecutableAtomicInstallAndDurableArtifacts(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	staged := filepath.Join(directory, "staged")
	writeTestFile(t, installed, "old", 0755)
	writeTestFile(t, staged, "new", 0700)
	oldDigest, err := fileSHA256(installed)
	if err != nil {
		t.Fatal(err)
	}
	newDigest, err := fileSHA256(staged)
	if err != nil {
		t.Fatal(err)
	}

	seen := map[string]bool{}
	hook := func(name string) error {
		seen[name] = true
		if _, err := os.Stat(installed); err != nil {
			t.Fatalf("installed binary missing at %s: %v", name, err)
		}
		switch name {
		case "after-stop":
			assertFileContents(t, installed, "old")
			if _, err := os.Stat(installed + ".previous"); !os.IsNotExist(err) {
				t.Fatalf("backup exists before stop completed")
			}
		case "after-backup":
			assertFileContents(t, installed, "old")
			assertFileContents(t, installed+".previous", "old")
			assertFileMode(t, staged, 0755)
		case "after-transaction", "before-replace":
			tx, exists, err := readReplaceTransaction(replaceTransactionPath(installed))
			if err != nil || !exists {
				t.Fatalf("transaction at %s: exists=%v err=%v", name, exists, err)
			}
			if tx.State != replaceStatePrepared || tx.PreviousSHA256 != oldDigest || tx.TargetSHA256 != newDigest {
				t.Fatalf("transaction at %s: %#v", name, tx)
			}
			assertFileMode(t, replaceTransactionPath(installed), 0600)
			assertFileContents(t, installed, "old")
			assertFileMode(t, staged, 0755)
		case "after-replace", "after-restart", "after-confirm":
			assertFileContents(t, installed, "new")
			assertFileMode(t, installed, 0755)
			tx, exists, err := readReplaceTransaction(replaceTransactionPath(installed))
			if err != nil || !exists || tx.State != replaceStatePrepared {
				t.Fatalf("transaction at %s: exists=%v tx=%#v err=%v", name, exists, tx, err)
			}
		case "after-commit":
			tx, exists, err := readReplaceTransaction(replaceTransactionPath(installed))
			if err != nil || !exists || tx.State != replaceStateCommitted {
				t.Fatalf("committed transaction: exists=%v tx=%#v err=%v", exists, tx, err)
			}
		}
		return nil
	}
	stops, restarts := 0, 0
	err = replaceExecutableWithHooks(staged, installed, func() error {
		stops++
		return nil
	}, func() error {
		restarts++
		return nil
	}, func() error { return nil }, func() error { return nil }, replaceHooks{point: hook})
	if err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{
		"after-stop", "after-backup", "after-transaction", "before-replace",
		"after-replace", "after-restart", "after-confirm", "after-commit",
	} {
		if !seen[name] {
			t.Fatalf("hook %s was not reached", name)
		}
	}
	assertFileContents(t, installed, "new")
	assertFileMode(t, installed, 0755)
	assertFileContents(t, installed+".previous", "old")
	if _, err := os.Stat(replaceTransactionPath(installed)); !os.IsNotExist(err) {
		t.Fatalf("transaction remains after success: %v", err)
	}
	for _, suffix := range []string{".previous.tmp", ".restore"} {
		if _, err := os.Stat(installed + suffix); !os.IsNotExist(err) {
			t.Fatalf("temporary path %s remains: %v", suffix, err)
		}
	}
	if stops != 1 || restarts != 1 {
		t.Fatalf("stops=%d restarts=%d, want 1/1", stops, restarts)
	}
}

func TestReplaceExecutableRecoveryAfterCrashAtEveryBoundary(t *testing.T) {
	crashErr := errors.New("simulated crash")
	points := []string{
		"after-stop", "after-backup", "after-transaction", "before-replace",
		"after-replace", "after-restart", "after-confirm", "after-commit",
	}
	for _, crashPoint := range points {
		t.Run(crashPoint, func(t *testing.T) {
			directory := t.TempDir()
			installed := filepath.Join(directory, "agent")
			staged := filepath.Join(directory, "staged")
			missingStaged := filepath.Join(directory, "missing-staged")
			writeTestFile(t, installed, "old", 0755)
			writeTestFile(t, staged, "new", 0700)

			crashed := false
			hook := func(name string) error {
				if _, err := os.Stat(installed); err != nil {
					t.Fatalf("installed binary missing at %s: %v", name, err)
				}
				if name == crashPoint {
					crashed = true
					return crashErr
				}
				return nil
			}
			stop, restart := 0, 0
			err := replaceExecutableWithHooks(staged, installed,
				func() error { stop++; return nil },
				func() error { restart++; return nil },
				nil, nil, replaceHooks{point: hook})
			if !crashed || !errors.Is(err, crashErr) {
				t.Fatalf("crash=%v err=%v", crashed, err)
			}

			// Simulate a later invocation after the crash/reboot. The candidate
			// is intentionally unavailable so recovery must leave the previous
			// or committed binary installed and report the failed new attempt.
			tracked := func(name string) error {
				if _, err := os.Stat(installed); err != nil {
					t.Fatalf("installed binary missing during recovery at %s: %v", name, err)
				}
				return nil
			}
			recoveryErr := replaceExecutableWithHooks(missingStaged, installed,
				func() error { stop++; return nil },
				func() error { restart++; return nil },
				nil, nil, replaceHooks{point: tracked})
			if recoveryErr == nil {
				t.Fatal("missing staged update unexpectedly succeeded")
			}
			if restart == 0 {
				t.Fatal("previous service was not restarted")
			}
			if _, err := os.Stat(replaceTransactionPath(installed)); !os.IsNotExist(err) {
				t.Fatalf("transaction remains after recovery: %v", err)
			}
			wantInstalled := "old"
			if crashPoint == "after-commit" {
				wantInstalled = "new"
			}
			assertFileContents(t, installed, wantInstalled)
		})
	}
}

func TestReplaceExecutableCrashDuringRollbackIsRecoverable(t *testing.T) {
	crashErr := errors.New("simulated crash")
	for _, crashPoint := range []string{"before-restore-file", "after-restore-file"} {
		t.Run(crashPoint, func(t *testing.T) {
			directory := t.TempDir()
			installed := filepath.Join(directory, "agent")
			staged := filepath.Join(directory, "staged")
			writeTestFile(t, installed, "old", 0755)
			writeTestFile(t, staged, "new", 0700)
			confirmErr := errors.New("target unhealthy")
			crashed := false
			hook := func(name string) error {
				if _, err := os.Stat(installed); err != nil {
					t.Fatalf("installed binary missing at %s: %v", name, err)
				}
				if name == crashPoint {
					crashed = true
					return crashErr
				}
				return nil
			}
			err := replaceExecutableWithHooks(staged, installed,
				func() error { return nil },
				func() error { return nil },
				func() error { return confirmErr },
				func() error { return nil },
				replaceHooks{point: hook})
			if !crashed || !errors.Is(err, crashErr) || !errors.Is(err, confirmErr) {
				t.Fatalf("crash=%v err=%v", crashed, err)
			}
			if crashPoint == "before-restore-file" {
				assertFileContents(t, installed, "new")
			} else {
				assertFileContents(t, installed, "old")
			}

			recoveryErr := replaceExecutable(filepath.Join(directory, "missing"),
				installed, func() error { return nil }, func() error { return nil }, nil, nil)
			if recoveryErr == nil {
				t.Fatal("missing staged update unexpectedly succeeded")
			}
			assertFileContents(t, installed, "old")
			if _, err := os.Stat(replaceTransactionPath(installed)); !os.IsNotExist(err) {
				t.Fatalf("transaction remains after recovery: %v", err)
			}
		})
	}
}

func writeTestFile(t *testing.T, path, contents string, mode os.FileMode) {
	t.Helper()
	if err := os.WriteFile(path, []byte(contents), mode); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(path, mode); err != nil {
		t.Fatal(err)
	}
}

func assertFileMode(t *testing.T, path string, want os.FileMode) {
	t.Helper()
	if runtime.GOOS == "windows" {
		return
	}
	info, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if got := info.Mode().Perm(); got != want {
		t.Fatalf("%s mode=%o want=%o", path, got, want)
	}
}
