package main

import (
	"bytes"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestExecuteVersionDoesNotExposeConfiguration(t *testing.T) {
	var stdout, stderr bytes.Buffer
	code := execute([]string{"version"}, &stdout, &stderr)
	if code != exitSuccess {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if !strings.Contains(stdout.String(), "dev unknown") ||
		!strings.Contains(stdout.String(), "development") ||
		strings.Contains(stdout.String(), "token") {
		t.Fatalf("unexpected version output: %q", stdout.String())
	}
}

func TestExecuteApplyUpdateRejectsIncompleteArguments(t *testing.T) {
	var stdout, stderr bytes.Buffer
	code := execute([]string{"apply-update", "--request", "/tmp/request.json"}, &stdout, &stderr)
	if code != exitInvalid {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if strings.Contains(stderr.String(), "/tmp/request.json") {
		t.Fatalf("arguments leaked: %q", stderr.String())
	}
}

func TestExecuteMigrateConvertsLegacyState(t *testing.T) {
	directory := t.TempDir()
	sourceConfig := filepath.Join(directory, "old-config.json")
	sourceQueue := filepath.Join(directory, "old-queue.json")
	serverConfig := filepath.Join(directory, "server-config.json")
	outputConfig := filepath.Join(directory, "new-config.json")
	outputQueue := filepath.Join(directory, "new-queue.json")
	if err := os.WriteFile(sourceConfig, []byte(`{"api_url":"https://old.example/api/v1/metrics","config_url":"https://old.example/api/v1/agent/config","token":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","queue_path":"/tmp/old.json"}`), 0600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(sourceQueue, []byte(`[{"sample_id":"one","sample_time":"2099-01-01T00:00:00Z","token":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}]`), 0600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(serverConfig, []byte(`{"api_url":"https://new.example/api/v1/metrics","config_url":"https://new.example/api/v1/agent/config","token":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","queue_path":"/tmp/new.json"}`), 0600); err != nil {
		t.Fatal(err)
	}
	var stdout, stderr bytes.Buffer
	code := execute([]string{"migrate", "--source-config", sourceConfig, "--source-queue", sourceQueue, "--server-config", serverConfig, "--output-config", outputConfig, "--output-queue", outputQueue}, &stdout, &stderr)
	if code != exitSuccess {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	contents, err := os.ReadFile(outputQueue)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(contents), `"token":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"`) {
		t.Fatalf("migration did not rotate queue credential: %s", contents)
	}
}

func TestExecuteCheckReportsClassifiedServerError(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		writer.WriteHeader(http.StatusInternalServerError)
	}))
	defer server.Close()
	directory := t.TempDir()
	configPath := filepath.Join(directory, "config.json")
	queuePath := filepath.Join(directory, "queue.json")
	token := strings.Repeat("a", 64)
	configJSON := `{"api_url":"` + server.URL + `/api/v1/metrics","config_url":"` + server.URL + `/api/v1/agent/config","token":"` + token + `","queue_path":"` + queuePath + `","verify_tls":false}`
	if err := os.WriteFile(configPath, []byte(configJSON), 0600); err != nil {
		t.Fatal(err)
	}

	var stdout, stderr bytes.Buffer
	code := execute([]string{"check", "--config", configPath, "--server"}, &stdout, &stderr)
	if code != exitPending {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if !strings.Contains(stderr.String(), "server_error") || !strings.Contains(stderr.String(), "HTTP 500") {
		t.Fatalf("missing classified diagnostic: %q", stderr.String())
	}
	if strings.Contains(stderr.String(), token) {
		t.Fatalf("token leaked: %q", stderr.String())
	}
}

func TestExecuteRejectsUnknownCommandWithoutLeakingArguments(t *testing.T) {
	var stdout, stderr bytes.Buffer
	code := execute([]string{"invalid", "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}, &stdout, &stderr)
	if code != exitInvalid {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if strings.Contains(stderr.String(), "aaaaaaaa") {
		t.Fatalf("invalid arguments leaked: %q", stderr.String())
	}
}

func TestExecuteActivateWritesConfiguration(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		if request.Header.Get("Authorization") != "Bearer "+strings.Repeat("a", 64) {
			t.Fatal("installer credential missing")
		}
		_, _ = writer.Write([]byte(`{"api_url":"https://monitor.example/api/v1/metrics","config_url":"https://monitor.example/api/v1/agent/config","token":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","queue_path":"%PROGRAMDATA%\\MirvMon\\Agent\\queue.json","interval_seconds":60,"verify_tls":true,"enabled":true,"monitor_services":[],"queue_limit":1000}`))
	}))
	defer server.Close()
	directory := t.TempDir()
	bootstrap := filepath.Join(directory, "bootstrap.json")
	output := filepath.Join(directory, "config.json")
	if err := os.WriteFile(bootstrap, []byte(`{"base_url":"`+server.URL+`","installer_credential":"`+strings.Repeat("a", 64)+`"}`), 0600); err != nil {
		t.Fatal(err)
	}
	var stdout, stderr bytes.Buffer
	code := execute([]string{"activate", "--bootstrap", bootstrap, "--output-config", output}, &stdout, &stderr)
	if code != exitSuccess {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	contents, err := os.ReadFile(output)
	if err != nil || !strings.Contains(string(contents), strings.Repeat("b", 64)) {
		t.Fatalf("configuration not written: %s err=%v", contents, err)
	}
}

func TestExecuteActivateRejectsInvalidArgumentsWithoutLeakingThem(t *testing.T) {
	secret := strings.Repeat("a", 64)
	var stdout, stderr bytes.Buffer
	code := execute([]string{"activate", "--bootstrap", secret}, &stdout, &stderr)
	if code != exitInvalid {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if strings.Contains(stderr.String(), secret) {
		t.Fatalf("activation argument leaked: %q", stderr.String())
	}
}

func TestExecuteInstallWindowsRejectsIncompleteArgumentsWithoutLeakingThem(t *testing.T) {
	secret := strings.Repeat("a", 64)
	var stdout, stderr bytes.Buffer
	code := execute([]string{"install-windows", "--bootstrap", secret}, &stdout, &stderr)
	if code != exitInvalid {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if !strings.Contains(stderr.String(), "invalid installation arguments") {
		t.Fatalf("wrong installer error: %q", stderr.String())
	}
	if strings.Contains(stderr.String(), secret) {
		t.Fatalf("installer argument leaked: %q", stderr.String())
	}
}

func TestExecuteRecoverUpdateDoesNotRequireConfigOrRequest(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	if err := os.WriteFile(installed, []byte("old-good"), 0755); err != nil {
		t.Fatal(err)
	}
	var stdout, stderr bytes.Buffer
	code := execute([]string{"recover-update", "--installed", installed}, &stdout, &stderr)
	if code != exitSuccess {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
}

func TestExecuteRecoverUpdateRejectsIncompleteArgumentsWithoutLeaking(t *testing.T) {
	secret := strings.Repeat("a", 64)
	var stdout, stderr bytes.Buffer
	code := execute([]string{"recover-update", secret}, &stdout, &stderr)
	if code != exitInvalid {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if strings.Contains(stderr.String(), secret) {
		t.Fatalf("arguments leaked: %q", stderr.String())
	}
}

func TestExecuteApplyRunsRecoveryBeforeConfigAndKeepsRequestOnFailure(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "agent")
	if err := os.WriteFile(installed, []byte("old-good"), 0755); err != nil {
		t.Fatal(err)
	}
	transactionPath := installed + ".update-transaction"
	if err := os.WriteFile(transactionPath, []byte("{corrupt"), 0600); err != nil {
		t.Fatal(err)
	}
	requestPath := filepath.Join(directory, "update-request.json")
	if err := os.WriteFile(requestPath, []byte(`{"id":"pending"}`), 0600); err != nil {
		t.Fatal(err)
	}
	var stdout, stderr bytes.Buffer
	code := execute([]string{
		"apply-update",
		"--config", filepath.Join(directory, "missing-config.json"),
		"--request", requestPath,
		"--installed", installed,
	}, &stdout, &stderr)
	if code != exitRuntime {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if !strings.Contains(stderr.String(), "agent update recovery failed") {
		t.Fatalf("recovery was not attempted before config: %q", stderr.String())
	}
	if _, err := os.Stat(requestPath); err != nil {
		t.Fatalf("request removed before recovery succeeded: %v", err)
	}
	contents, err := os.ReadFile(transactionPath)
	if err != nil || string(contents) != "{corrupt" {
		t.Fatalf("journal changed on recovery failure: %q err=%v", contents, err)
	}
}

func TestExecuteApplyInstallsRecoveryHelperBeforeConfig(t *testing.T) {
	directory := t.TempDir()
	installed := filepath.Join(directory, "mirvmon-agent")
	if err := os.WriteFile(installed, []byte("old-good"), 0755); err != nil {
		t.Fatal(err)
	}
	var stdout, stderr bytes.Buffer
	code := execute([]string{
		"apply-update",
		"--config", filepath.Join(directory, "missing-config.json"),
		"--request", filepath.Join(directory, "missing-request.json"),
		"--installed", installed,
	}, &stdout, &stderr)
	if code != exitInvalid {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	helper := installed + "-recovery"
	info, err := os.Stat(helper)
	if err != nil || !info.Mode().IsRegular() {
		t.Fatalf("recovery helper not installed: %v", err)
	}
}

func TestExecuteConfigureRecoveryRejectsIncompleteArgumentsWithoutLeaking(t *testing.T) {
	secret := strings.Repeat("a", 64)
	var stdout, stderr bytes.Buffer
	code := execute([]string{"configure-recovery", secret}, &stdout, &stderr)
	if code != exitInvalid {
		t.Fatalf("exit=%d stderr=%s", code, stderr.String())
	}
	if strings.Contains(stderr.String(), secret) {
		t.Fatalf("arguments leaked: %q", stderr.String())
	}
}
