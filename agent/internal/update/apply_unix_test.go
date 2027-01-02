//go:build !windows

package update

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"
)

func TestCheckCandidateIdentityTimeout(t *testing.T) {
	script := writeShellScript(t, "#!/bin/sh\nexec sleep 5\n")
	started := time.Now()
	err := checkCandidateIdentity(script, "v0.4.3", "linux-amd64", 100*time.Millisecond)
	if err == nil || !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("err=%v", err)
	}
	if elapsed := time.Since(started); elapsed > 2*time.Second {
		t.Fatalf("timeout took %s", elapsed)
	}
	if !strings.Contains(err.Error(), "timed out") {
		t.Fatalf("error does not identify timeout: %v", err)
	}
}

func TestVersionCheckTimeoutKillsChildInheritingStdout(t *testing.T) {
	directory := t.TempDir()
	pidPath := filepath.Join(directory, "child.pid")
	script := filepath.Join(directory, "inherited-stdout.sh")
	body := fmt.Sprintf("#!/bin/sh\nsleep 5 &\necho $! > %q\nwait\n", pidPath)
	if err := os.WriteFile(script, []byte(body), 0700); err != nil {
		t.Fatal(err)
	}
	started := time.Now()
	err := checkCandidateIdentity(script, "v0.4.3", "linux-amd64", 100*time.Millisecond)
	if err == nil || !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("err=%v", err)
	}
	if elapsed := time.Since(started); elapsed > 2*time.Second {
		t.Fatalf("version timeout with inherited stdout took %s", elapsed)
	}
	assertChildExited(t, pidPath)
}

func TestVersionCheckBoundsNormalExitWithInheritedStdoutChild(t *testing.T) {
	directory := t.TempDir()
	pidPath := filepath.Join(directory, "child.pid")
	platform := runtime.GOOS + "/" + runtime.GOARCH
	script := filepath.Join(directory, "normal-exit.sh")
	body := fmt.Sprintf("#!/bin/sh\necho 'v0.4.3 test %s linux-amd64'\nsleep 5 &\necho $! > %q\nexit 0\n", platform, pidPath)
	if err := os.WriteFile(script, []byte(body), 0700); err != nil {
		t.Fatal(err)
	}
	started := time.Now()
	err := checkCandidateIdentity(script, "v0.4.3", "linux-amd64", 5*time.Second)
	if err == nil {
		t.Fatal("lingering stdio child was accepted")
	}
	if elapsed := time.Since(started); elapsed > 2*time.Second {
		t.Fatalf("normal exit with inherited stdout took %s", elapsed)
	}
	assertChildExited(t, pidPath)
}

func assertChildExited(t *testing.T, pidPath string) {
	t.Helper()
	contents, err := os.ReadFile(pidPath)
	if err != nil {
		t.Fatal(err)
	}
	pid, err := strconv.Atoi(strings.TrimSpace(string(contents)))
	if err != nil {
		t.Fatalf("pid=%q err=%v", contents, err)
	}
	deadline := time.Now().Add(2 * time.Second)
	for {
		if processExitedOrZombie(pid) {
			return
		}
		if time.Now().After(deadline) {
			t.Fatalf("descendant pid %d still alive after timeout", pid)
		}
		time.Sleep(10 * time.Millisecond)
	}
}

func processExitedOrZombie(pid int) bool {
	if err := syscall.Kill(pid, 0); errors.Is(err, syscall.ESRCH) {
		return true
	}
	contents, err := os.ReadFile(fmt.Sprintf("/proc/%d/stat", pid))
	if err != nil {
		return os.IsNotExist(err)
	}
	text := string(contents)
	index := strings.LastIndex(text, ")")
	if index < 0 || index+2 >= len(text) {
		return false
	}
	return strings.HasPrefix(strings.TrimSpace(text[index+1:]), "Z")
}

func TestCheckCandidateIdentityValidatesOutput(t *testing.T) {
	platform := runtime.GOOS + "/" + runtime.GOARCH
	good := writeShellScript(t, fmt.Sprintf("#!/bin/sh\necho 'v0.4.3 abc %s linux-amd64'\n", platform))
	if err := checkCandidateIdentity(good, "v0.4.3", "linux-amd64", time.Second); err != nil {
		t.Fatal(err)
	}
	bad := writeShellScript(t, fmt.Sprintf("#!/bin/sh\necho 'v0.4.4 abc %s linux-amd64'\n", platform))
	if err := checkCandidateIdentity(bad, "v0.4.3", "linux-amd64", time.Second); !errors.Is(err, ErrIdentityMismatch) {
		t.Fatalf("err=%v", err)
	}
}

func TestRunCommandWithTimeoutBoundsExternalCommands(t *testing.T) {
	started := time.Now()
	err := runCommandWithTimeout(100*time.Millisecond, "sh", "-c", "exec sleep 5")
	if err == nil || !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("err=%v", err)
	}
	if elapsed := time.Since(started); elapsed > 2*time.Second {
		t.Fatalf("timeout took %s", elapsed)
	}
	if err := runCommandWithTimeout(time.Second, "sh", "-c", "exit 0"); err != nil {
		t.Fatal(err)
	}
	if err := runCommandWithTimeout(time.Second, "sh", "-c", "exit 7"); err == nil {
		t.Fatal("nonzero command unexpectedly succeeded")
	}
}

func TestRecoverInterruptedUsesSystemctlAndRetainsJournalOnStatusFailure(t *testing.T) {
	directory := t.TempDir()
	fakeBin := filepath.Join(directory, "bin")
	if err := os.MkdirAll(fakeBin, 0755); err != nil {
		t.Fatal(err)
	}
	logPath := filepath.Join(directory, "systemctl.log")
	failPath := filepath.Join(directory, "fail-status")
	script := filepath.Join(fakeBin, "systemctl")
	body := fmt.Sprintf("#!/bin/sh\necho \"$*\" >> %q\nif [ \"$1\" = is-active ] && [ -f %q ]; then exit 3; fi\nexit 0\n", logPath, failPath)
	if err := os.WriteFile(script, []byte(body), 0755); err != nil {
		t.Fatal(err)
	}
	previousPath := os.Getenv("PATH")
	if err := os.Setenv("PATH", fakeBin+":"+previousPath); err != nil {
		t.Fatal(err)
	}
	defer os.Setenv("PATH", previousPath)
	previousDetector := detectSystemd
	detectSystemd = func() bool { return true }
	defer func() { detectSystemd = previousDetector }()

	installed := filepath.Join(directory, "agent")
	writePreparedTransaction(t, installed, "old-good", "new-unconfirmed")
	if err := RecoverInterrupted(installed); err != nil {
		t.Fatal(err)
	}
	assertFileContents(t, installed, "old-good")
	if _, exists, err := readReplaceTransaction(replaceTransactionPath(installed)); err != nil || exists {
		t.Fatalf("journal after successful systemctl recovery: exists=%v err=%v", exists, err)
	}
	actions := readServiceLog(t, logPath)
	for _, want := range []string{"stop mirvmon-agent.service", "restart mirvmon-agent.service", "is-active --quiet mirvmon-agent.service"} {
		if !strings.Contains(actions, want) {
			t.Fatalf("systemctl log %q missing %q", actions, want)
		}
	}

	if err := os.WriteFile(failPath, []byte("fail"), 0600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(logPath, nil, 0600); err != nil {
		t.Fatal(err)
	}
	writePreparedTransaction(t, installed, "old-good", "new-unconfirmed")
	err := RecoverInterrupted(installed)
	if !errors.Is(err, ErrRecoveryPending) {
		t.Fatalf("status failure err=%v", err)
	}
	assertFileContents(t, installed, "old-good")
	if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(installed)); readErr != nil || !exists {
		t.Fatalf("journal removed despite status failure: exists=%v err=%v", exists, readErr)
	}
	if err := os.Remove(failPath); err != nil {
		t.Fatal(err)
	}
	if err := RecoverInterrupted(installed); err != nil {
		t.Fatal(err)
	}
	if _, exists, err := readReplaceTransaction(replaceTransactionPath(installed)); err != nil || exists {
		t.Fatalf("journal after retry recovery: exists=%v err=%v", exists, err)
	}
}

func TestLinuxServiceCommandTimeoutAndAction(t *testing.T) {
	directory := t.TempDir()
	logPath := filepath.Join(directory, "actions")
	okScript := writeShellScript(t, fmt.Sprintf("#!/bin/sh\necho \"$1\" >> %q\nexit 0\n", logPath))
	if err := runLinuxAgentServiceCommand("restart", false, okScript, failingLookPath, time.Second); err != nil {
		t.Fatal(err)
	}
	contents, err := os.ReadFile(logPath)
	if err != nil || strings.TrimSpace(string(contents)) != "restart" {
		t.Fatalf("actions=%q err=%v", contents, err)
	}

	slowScript := writeShellScript(t, "#!/bin/sh\nexec sleep 5\n")
	started := time.Now()
	err = runLinuxAgentServiceCommand("stop", false, slowScript, failingLookPath, 100*time.Millisecond)
	if err == nil || !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("err=%v", err)
	}
	if elapsed := time.Since(started); elapsed > 2*time.Second {
		t.Fatalf("service timeout took %s", elapsed)
	}
	if !strings.Contains(err.Error(), "timed out") {
		t.Fatalf("error does not identify timeout: %v", err)
	}
}

func writeShellScript(t *testing.T, body string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "script.sh")
	if err := os.WriteFile(path, []byte(body), 0700); err != nil {
		t.Fatal(err)
	}
	return path
}

func failingLookPath(string) (string, error) {
	return "", errors.New("not found")
}
