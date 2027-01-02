//go:build !windows

package update

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/mirivlad/mirvmon/agent/internal/health"
)

func TestCrashHelperProcess(t *testing.T) {
	mode := os.Getenv("MIRVMON_CRASH_HELPER")
	if mode == "" {
		return
	}
	platformService = helperFakeService().operations()
	installed := os.Getenv("MIRVMON_HELPER_INSTALLED")
	switch mode {
	case "apply":
		requestPath := os.Getenv("MIRVMON_HELPER_REQUEST")
		payload, err := os.ReadFile(requestPath)
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		var command Command
		if err := json.Unmarshal(payload, &command); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		target := os.Getenv("MIRVMON_CRASH_POINT")
		ready := os.Getenv("MIRVMON_CRASH_READY")
		replacePointHook = func(point string) error {
			if point != target {
				return nil
			}
			temporary := ready + ".tmp"
			if err := os.WriteFile(temporary, []byte(point), 0600); err != nil {
				return err
			}
			if err := os.Rename(temporary, ready); err != nil {
				return err
			}
			select {}
		}
		_, err = Apply(requestPath, installed, 0, &command)
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		os.Exit(0)
	case "recover":
		if err := RecoverInterrupted(installed); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		os.Exit(0)
	default:
		os.Exit(2)
	}
}

func helperFakeService() *fakeServiceOperations {
	logPath := os.Getenv("MIRVMON_FAKE_SERVICE_LOG")
	appendAction := func(action string) {
		file, err := os.OpenFile(logPath, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0600)
		if err == nil {
			_, _ = file.WriteString(action + "\n")
			_ = file.Close()
		}
	}
	return &fakeServiceOperations{
		stopFn: func() error {
			appendAction("stop")
			return nil
		},
		restartFn: func() error {
			appendAction("restart")
			if os.Getenv("MIRVMON_FAKE_RESTART_FAIL") == "1" {
				return errors.New("restart failed")
			}
			if os.Getenv("MIRVMON_FAKE_RESTART_FAIL_ONCE") == "1" {
				countPath := logPath + ".restart-count"
				count := 0
				if contents, err := os.ReadFile(countPath); err == nil {
					count, _ = strconv.Atoi(strings.TrimSpace(string(contents)))
				}
				count++
				_ = os.WriteFile(countPath, []byte(strconv.Itoa(count)), 0600)
				if count == 1 {
					return errors.New("first restart failed")
				}
			}
			return nil
		},
		ensureFn: func() error {
			appendAction("ensure")
			return nil
		},
	}
}

type processFixture struct {
	directory string
	installed string
	request   string
	logPath   string
	readyPath string
	command   Command
}

func newProcessFixture(t *testing.T) processFixture {
	t.Helper()
	directory := t.TempDir()
	installed := filepath.Join(directory, "install", "agent")
	if err := os.MkdirAll(filepath.Dir(installed), 0755); err != nil {
		t.Fatal(err)
	}
	writeTestFile(t, installed, "old-good", 0755)
	stateDir := filepath.Join(directory, "state")
	if err := os.MkdirAll(stateDir, 0700); err != nil {
		t.Fatal(err)
	}
	platform := runtime.GOOS + "/" + runtime.GOARCH
	script := fmt.Sprintf("#!/bin/sh\necho 'v0.4.3 testcommit %s linux-amd64'\n", platform)
	staged := filepath.Join(stateDir, "update-staged")
	writeTestFile(t, staged, script, 0700)
	digest := sha256.Sum256([]byte(script))
	command := Command{
		ID:            "20000000-0000-4000-8000-000000000001",
		TargetVersion: "v0.4.3",
		Artifact:      "linux-amd64",
		SHA256:        hex.EncodeToString(digest[:]),
		Size:          int64(len(script)),
	}
	request := filepath.Join(stateDir, "update-request.json")
	payload, err := json.Marshal(command)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(request, payload, 0600); err != nil {
		t.Fatal(err)
	}
	queuePath := filepath.Join(stateDir, "queue.json")
	healthStore := health.New(queuePath)
	if err := healthStore.Write(health.Status{AgentVersion: command.TargetVersion, State: "accepted"}); err != nil {
		t.Fatal(err)
	}
	store := NewStore(queuePath)
	if _, accepted, err := store.Accept(command); err != nil || !accepted {
		t.Fatalf("accept=%v err=%v", accepted, err)
	}
	if err := store.Advance(command.ID, StateDownloading, ""); err != nil {
		t.Fatal(err)
	}
	if err := store.Advance(command.ID, StateInstalling, ""); err != nil {
		t.Fatal(err)
	}
	return processFixture{
		directory: directory,
		installed: installed,
		request:   request,
		logPath:   filepath.Join(directory, "service.log"),
		readyPath: filepath.Join(directory, "crash.ready"),
		command:   command,
	}
}

func TestApplyProcessKillAtBoundariesAndTrustedRecoveryEntry(t *testing.T) {
	points := []string{
		"after-transaction", "after-stop", "after-backup", "before-replace",
		"after-replace", "after-restart", "after-confirm", "after-commit",
	}
	for _, point := range points {
		t.Run(point, func(t *testing.T) {
			fixture := newProcessFixture(t)
			ready, err := runHelperUntilKilled(t, "apply", fixture, map[string]string{
				"MIRVMON_CRASH_POINT": point,
			})
			if err != nil {
				t.Fatalf("helper before ready: %v", err)
			}
			if ready != point {
				t.Fatalf("ready=%q want=%q", ready, point)
			}
			assertFileExists(t, fixture.installed)
			if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(fixture.installed)); readErr != nil || !exists {
				t.Fatalf("journal missing after kill at %s: exists=%v err=%v", point, exists, readErr)
			}
			target := point == "after-replace" || point == "after-restart" || point == "after-confirm" || point == "after-commit"
			if target {
				contents, err := os.ReadFile(fixture.installed)
				if err != nil || strings.HasPrefix(string(contents), "old-good") {
					t.Fatalf("installed after kill at %s=%q err=%v", point, contents, err)
				}
			} else {
				assertFileContents(t, fixture.installed, "old-good")
			}

			truncateFile(t, fixture.logPath)
			if point != "after-commit" {
				failed := runHelperProcess(t, "recover", fixture, map[string]string{
					"MIRVMON_FAKE_RESTART_FAIL": "1",
				})
				if failed.exitCode == 0 {
					t.Fatalf("recovery with failing service unexpectedly succeeded at %s", point)
				}
				assertFileContents(t, fixture.installed, "old-good")
				if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(fixture.installed)); readErr != nil || !exists {
					t.Fatalf("journal removed despite failed service at %s: exists=%v err=%v", point, exists, readErr)
				}
				if calls := readServiceLog(t, fixture.logPath); calls != "stop\nrestart\n" {
					t.Fatalf("failing recovery calls=%q at %s", calls, point)
				}
				truncateFile(t, fixture.logPath)
			}
			success := runHelperProcess(t, "recover", fixture, nil)
			if success.exitCode != 0 {
				t.Fatalf("recovery failed at %s: code=%d stderr=%s", point, success.exitCode, success.stderr)
			}
			if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(fixture.installed)); readErr != nil || exists {
				t.Fatalf("journal after recovery at %s: exists=%v err=%v", point, exists, readErr)
			}
			if point == "after-commit" {
				if calls := readServiceLog(t, fixture.logPath); calls != "ensure\n" {
					t.Fatalf("committed recovery service calls: %q", calls)
				}
				if contents, _ := os.ReadFile(fixture.installed); string(contents) == "old-good" {
					t.Fatalf("committed target was rolled back at %s", point)
				}
				return
			}
			assertFileContents(t, fixture.installed, "old-good")
			if calls := readServiceLog(t, fixture.logPath); calls != "stop\nrestart\n" {
				t.Fatalf("recovery calls=%q at %s", calls, point)
			}
		})
	}
}

func TestApplyProcessKillDuringRollbackAndRecoveryEntry(t *testing.T) {
	for _, point := range []string{"before-restore-file", "after-restore-file"} {
		t.Run(point, func(t *testing.T) {
			fixture := newProcessFixture(t)
			ready, err := runHelperUntilKilled(t, "apply", fixture, map[string]string{
				"MIRVMON_CRASH_POINT":            point,
				"MIRVMON_FAKE_RESTART_FAIL_ONCE": "1",
			})
			if err != nil || ready != point {
				t.Fatalf("ready=%q err=%v", ready, err)
			}
			if point == "before-restore-file" {
				contents, _ := os.ReadFile(fixture.installed)
				if string(contents) == "old-good" {
					t.Fatal("target was restored before before-restore-file")
				}
			} else {
				assertFileContents(t, fixture.installed, "old-good")
			}
			if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(fixture.installed)); readErr != nil || !exists {
				t.Fatalf("journal missing after rollback kill at %s: exists=%v err=%v", point, exists, readErr)
			}
			truncateFile(t, fixture.logPath)
			success := runHelperProcess(t, "recover", fixture, nil)
			if success.exitCode != 0 {
				t.Fatalf("recovery after rollback kill failed: %s", success.stderr)
			}
			assertFileContents(t, fixture.installed, "old-good")
			if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(fixture.installed)); readErr != nil || exists {
				t.Fatalf("journal remains after rollback recovery: exists=%v err=%v", exists, readErr)
			}
			if calls := readServiceLog(t, fixture.logPath); calls != "stop\nrestart\n" {
				t.Fatalf("recovery calls=%q", calls)
			}
		})
	}
}

type helperResult struct {
	exitCode int
	stderr   string
}

func runHelperProcess(t *testing.T, mode string, fixture processFixture, extra map[string]string) helperResult {
	t.Helper()
	command := exec.Command(os.Args[0], "-test.run=^TestCrashHelperProcess$")
	env := append(os.Environ(),
		"MIRVMON_CRASH_HELPER="+mode,
		"MIRVMON_HELPER_INSTALLED="+fixture.installed,
		"MIRVMON_HELPER_REQUEST="+fixture.request,
		"MIRVMON_FAKE_SERVICE_LOG="+fixture.logPath,
	)
	for key, value := range extra {
		env = append(env, key+"="+value)
	}
	command.Env = env
	var stderr bytes.Buffer
	command.Stderr = &stderr
	err := command.Run()
	code := 0
	if err != nil {
		var exit *exec.ExitError
		if errors.As(err, &exit) {
			code = exit.ExitCode()
		} else {
			code = -1
		}
	}
	return helperResult{exitCode: code, stderr: stderr.String()}
}

func runHelperUntilKilled(t *testing.T, mode string, fixture processFixture, extra map[string]string) (string, error) {
	t.Helper()
	command := exec.Command(os.Args[0], "-test.run=^TestCrashHelperProcess$")
	env := append(os.Environ(),
		"MIRVMON_CRASH_HELPER="+mode,
		"MIRVMON_HELPER_INSTALLED="+fixture.installed,
		"MIRVMON_HELPER_REQUEST="+fixture.request,
		"MIRVMON_FAKE_SERVICE_LOG="+fixture.logPath,
		"MIRVMON_CRASH_READY="+fixture.readyPath,
	)
	for key, value := range extra {
		env = append(env, key+"="+value)
	}
	command.Env = env
	var stderr bytes.Buffer
	command.Stderr = &stderr
	if err := command.Start(); err != nil {
		return "", err
	}
	done := make(chan error, 1)
	go func() { done <- command.Wait() }()
	deadline := time.Now().Add(10 * time.Second)
	for {
		if contents, err := os.ReadFile(fixture.readyPath); err == nil {
			_ = command.Process.Kill()
			<-done
			return strings.TrimSpace(string(contents)), nil
		}
		select {
		case err := <-done:
			return "", fmt.Errorf("helper exited before crash point (%v): %s", err, stderr.String())
		default:
		}
		if time.Now().After(deadline) {
			_ = command.Process.Kill()
			<-done
			return "", fmt.Errorf("timeout waiting for crash point: %s", stderr.String())
		}
		time.Sleep(10 * time.Millisecond)
	}
}

func assertFileExists(t *testing.T, path string) {
	t.Helper()
	if _, err := os.Stat(path); err != nil {
		t.Fatalf("%s missing: %v", path, err)
	}
}

func truncateFile(t *testing.T, path string) {
	t.Helper()
	if err := os.WriteFile(path, nil, 0600); err != nil {
		t.Fatal(err)
	}
}

func readServiceLog(t *testing.T, path string) string {
	t.Helper()
	contents, err := os.ReadFile(path)
	if err != nil && !os.IsNotExist(err) {
		t.Fatal(err)
	}
	return string(contents)
}

func TestConcurrentRecoveryWaitsForActiveUpdaterAndKillReleasesLock(t *testing.T) {
	fixture := newProcessFixture(t)
	command, done, stderr := startHelperUntilReady(t, "apply", fixture, map[string]string{
		"MIRVMON_CRASH_POINT": "after-replace",
	})
	defer func() {
		if command.ProcessState == nil {
			_ = command.Process.Kill()
			<-done
		}
	}()
	assertFileMode(t, fixture.installed+".update-lock", 0600)
	truncateFile(t, fixture.logPath)

	started := time.Now()
	blocked := runHelperProcess(t, "recover", fixture, nil)
	elapsed := time.Since(started)
	if blocked.exitCode == 0 {
		t.Fatalf("recovery succeeded while updater held the lock: %s", blocked.stderr)
	}
	if elapsed > 5*time.Second {
		t.Fatalf("lock wait was not bounded: %s", elapsed)
	}
	contents, err := os.ReadFile(fixture.installed)
	if err != nil || string(contents) == "old-good" {
		t.Fatalf("concurrent recovery rolled back active updater: installed=%q err=%v", contents, err)
	}
	if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(fixture.installed)); readErr != nil || !exists {
		t.Fatalf("journal changed by blocked recovery: exists=%v err=%v", exists, readErr)
	}
	if calls := readServiceLog(t, fixture.logPath); calls != "" {
		t.Fatalf("blocked recovery touched service: %q", calls)
	}

	if err := command.Process.Kill(); err != nil {
		t.Fatal(err)
	}
	<-done
	truncateFile(t, fixture.logPath)
	success := runHelperProcess(t, "recover", fixture, nil)
	if success.exitCode != 0 {
		t.Fatalf("recovery after killed updater failed: %s", success.stderr)
	}
	assertFileContents(t, fixture.installed, "old-good")
	if _, exists, readErr := readReplaceTransaction(replaceTransactionPath(fixture.installed)); readErr != nil || exists {
		t.Fatalf("journal after recovery: exists=%v err=%v", exists, readErr)
	}
	if calls := readServiceLog(t, fixture.logPath); calls != "stop\nrestart\n" {
		t.Fatalf("recovery calls=%q", calls)
	}
	_ = stderr
}

func startHelperUntilReady(t *testing.T, mode string, fixture processFixture, extra map[string]string) (*exec.Cmd, <-chan error, *bytes.Buffer) {
	t.Helper()
	command := exec.Command(os.Args[0], "-test.run=^TestCrashHelperProcess$")
	env := append(os.Environ(),
		"MIRVMON_CRASH_HELPER="+mode,
		"MIRVMON_HELPER_INSTALLED="+fixture.installed,
		"MIRVMON_HELPER_REQUEST="+fixture.request,
		"MIRVMON_FAKE_SERVICE_LOG="+fixture.logPath,
		"MIRVMON_CRASH_READY="+fixture.readyPath,
	)
	for key, value := range extra {
		env = append(env, key+"="+value)
	}
	command.Env = env
	var stderr bytes.Buffer
	command.Stderr = &stderr
	if err := command.Start(); err != nil {
		t.Fatal(err)
	}
	done := make(chan error, 1)
	go func() { done <- command.Wait() }()
	deadline := time.Now().Add(10 * time.Second)
	for {
		if _, err := os.ReadFile(fixture.readyPath); err == nil {
			return command, done, &stderr
		}
		select {
		case err := <-done:
			t.Fatalf("helper exited before ready (%v): %s", err, stderr.String())
		default:
		}
		if time.Now().After(deadline) {
			_ = command.Process.Kill()
			<-done
			t.Fatalf("timeout waiting for helper ready: %s", stderr.String())
		}
		time.Sleep(10 * time.Millisecond)
	}
}
