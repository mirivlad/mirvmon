//go:build !windows

package update

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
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
