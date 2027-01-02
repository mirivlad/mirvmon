package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"time"

	"github.com/mirivlad/mirvmon/agent/internal/buildinfo"
	"github.com/mirivlad/mirvmon/agent/internal/collector"
	"github.com/mirivlad/mirvmon/agent/internal/config"
	"github.com/mirivlad/mirvmon/agent/internal/diagnostic"
	"github.com/mirivlad/mirvmon/agent/internal/enroll"
	"github.com/mirivlad/mirvmon/agent/internal/migrate"
	"github.com/mirivlad/mirvmon/agent/internal/probe"
	"github.com/mirivlad/mirvmon/agent/internal/protocol"
	"github.com/mirivlad/mirvmon/agent/internal/queue"
	"github.com/mirivlad/mirvmon/agent/internal/runner"
	"github.com/mirivlad/mirvmon/agent/internal/transport"
	"github.com/mirivlad/mirvmon/agent/internal/update"
	"github.com/mirivlad/mirvmon/agent/internal/wininstall"
)

const (
	exitSuccess = 0
	exitRuntime = 1
	exitInvalid = 2
	exitPending = 3
)

func main() {
	os.Exit(execute(os.Args[1:], os.Stdout, os.Stderr))
}

func execute(arguments []string, stdout, stderr io.Writer) int {
	if len(arguments) == 0 {
		fmt.Fprintln(stderr, "usage: mirvmon-agent <run|check|once|migrate|activate|install-windows|apply-update|recover-update|version>")
		return exitInvalid
	}
	switch arguments[0] {
	case "version":
		if len(arguments) != 1 {
			fmt.Fprintln(stderr, "usage: mirvmon-agent version")
			return exitInvalid
		}
		fmt.Fprintf(stdout, "%s %s %s/%s %s\n", buildinfo.Version, buildinfo.Commit, runtime.GOOS, runtime.GOARCH, buildinfo.Artifact)
		return exitSuccess
	case "run", "once", "check":
		return executeConfigured(arguments, stdout, stderr)
	case "migrate":
		return executeMigrate(arguments[1:], stderr)
	case "activate":
		return executeActivate(arguments[1:], stderr)
	case "install-windows":
		return executeInstallWindows(arguments[1:], stdout, stderr)
	case "apply-update":
		return executeApply(arguments[1:], stderr)
	case "recover-update":
		return executeRecover(arguments[1:], stderr)
	case "recover-watch":
		return executeRecoverWatch(arguments[1:], stderr)
	case "configure-recovery":
		return executeConfigureRecovery(arguments[1:], stderr)
	default:
		fmt.Fprintln(stderr, "unknown command")
		return exitInvalid
	}
}

func executeInstallWindows(arguments []string, stdout, stderr io.Writer) int {
	flags := flag.NewFlagSet("install-windows", flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	bootstrapPath := flags.String("bootstrap", "", "protected installer bootstrap")
	expectedVersion := flags.String("expected-version", "", "selected release version")
	expectedArtifact := flags.String("expected-artifact", "", "selected artifact key")
	expectedSHA256 := flags.String("expected-sha256", "", "selected artifact digest")
	expectedSize := flags.Int64("expected-size", 0, "selected artifact size")
	if err := flags.Parse(arguments); err != nil || *bootstrapPath == "" || *expectedVersion == "" ||
		*expectedArtifact == "" || *expectedSHA256 == "" || *expectedSize < 1 || flags.NArg() != 0 {
		fmt.Fprintln(stderr, "invalid installation arguments")
		return exitInvalid
	}
	installDir, stateDir, err := wininstall.DefaultDirectories()
	if err != nil {
		fmt.Fprintln(stderr, "Windows installation unavailable")
		return exitRuntime
	}
	executablePath, err := os.Executable()
	if err != nil {
		fmt.Fprintln(stderr, "Windows installation unavailable")
		return exitRuntime
	}
	err = wininstall.Install(context.Background(), wininstall.Request{
		BootstrapPath:    *bootstrapPath,
		ExecutablePath:   executablePath,
		ExpectedVersion:  *expectedVersion,
		ExpectedArtifact: *expectedArtifact,
		ExpectedSHA256:   *expectedSHA256,
		ExpectedSize:     *expectedSize,
		CurrentVersion:   buildinfo.Version,
		CurrentArtifact:  buildinfo.Artifact,
		InstallDir:       installDir,
		StateDir:         stateDir,
		Platform:         wininstall.NewPlatform(),
	})
	if err != nil {
		fmt.Fprintln(stderr, err)
		return exitRuntime
	}
	fmt.Fprintln(stdout, "MirvMon agent installed and MirvMonAgent is running.")
	return exitSuccess
}

func executeActivate(arguments []string, stderr io.Writer) int {
	flags := flag.NewFlagSet("activate", flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	bootstrapPath := flags.String("bootstrap", "", "protected installer bootstrap")
	outputConfig := flags.String("output-config", "", "staged native configuration")
	if err := flags.Parse(arguments); err != nil || *bootstrapPath == "" || *outputConfig == "" || flags.NArg() != 0 {
		fmt.Fprintln(stderr, "invalid activation arguments")
		return exitInvalid
	}
	if err := enroll.Activate(context.Background(), enroll.Request{
		BootstrapPath: *bootstrapPath,
		OutputConfig:  *outputConfig,
	}); err != nil {
		fmt.Fprintln(stderr, "agent activation failed")
		return exitRuntime
	}
	return exitSuccess
}

func executeApply(arguments []string, stderr io.Writer) int {
	flags := flag.NewFlagSet("apply-update", flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	configPath := flags.String("config", "", "configuration file")
	requestPath := flags.String("request", "", "fixed update request")
	installedPath := flags.String("installed", "", "installed executable")
	parentPID := flags.Int("parent", 0, "service process to wait for")
	if err := flags.Parse(arguments); err != nil || *configPath == "" || *requestPath == "" || *installedPath == "" || *parentPID < 0 || flags.NArg() != 0 {
		fmt.Fprintln(stderr, "invalid update arguments")
		return exitInvalid
	}
	if err := update.RecoverInterrupted(*installedPath); err != nil {
		fmt.Fprintln(stderr, "agent update recovery failed")
		return exitRuntime
	}
	if err := update.EnsureRecoveryHelper(*installedPath); err != nil {
		fmt.Fprintln(stderr, "agent update recovery helper failed")
		return exitRuntime
	}
	if update.ShouldConfigureServiceRecovery(*installedPath) {
		if err := update.ConfigureServiceRecovery(*installedPath); err != nil {
			fmt.Fprintln(stderr, "agent update recovery configuration failed")
			return exitRuntime
		}
	}
	configuration, _, err := config.Load(*configPath)
	if err != nil {
		fmt.Fprintln(stderr, "invalid configuration")
		return exitInvalid
	}
	client := transport.New(configuration)
	remote, authErr := client.PullConfig(context.Background())
	if authErr != nil || remote.UpdateCommand == nil {
		_ = os.Remove(update.HandoffPath(*requestPath))
		_ = os.Remove(*requestPath)
		if err := update.PlatformRecoverHandoff(*parentPID); err != nil {
			fmt.Fprintln(stderr, "agent update recovery failed")
			return exitRuntime
		}
		fmt.Fprintln(stderr, "agent update authorization failed")
		return exitPending
	}
	command, applyErr := update.Apply(
		*requestPath,
		*installedPath,
		*parentPID,
		remote.UpdateCommand,
	)
	state, errorCode := update.StateAwaitingRestart, ""
	if applyErr != nil {
		state, errorCode = update.StateFailed, "apply_failed"
	}
	if applyErr != nil && (errors.Is(applyErr, update.ErrRecoveryPending) || errors.Is(applyErr, update.ErrUpdateLocked)) {
		fmt.Fprintln(stderr, "agent update recovery pending")
		return exitRuntime
	}
	reportErr := client.ReportUpdate(context.Background(), command, state, errorCode)
	_ = os.Remove(*requestPath)
	if applyErr != nil || reportErr != nil {
		fmt.Fprintln(stderr, "agent update failed")
		return exitRuntime
	}
	return exitSuccess
}

func executeRecover(arguments []string, stderr io.Writer) int {
	flags := flag.NewFlagSet("recover-update", flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	installedPath := flags.String("installed", "", "installed executable")
	ensureService := flags.Bool("ensure-service", false, "ensure the installed agent service is running")
	if err := flags.Parse(arguments); err != nil || *installedPath == "" || flags.NArg() != 0 {
		fmt.Fprintln(stderr, "invalid update recovery arguments")
		return exitInvalid
	}
	var err error
	if *ensureService {
		err = update.RecoverInterruptedAndEnsureService(*installedPath)
	} else {
		err = update.RecoverInterrupted(*installedPath)
	}
	if err != nil {
		fmt.Fprintln(stderr, "agent update recovery failed")
		return exitRuntime
	}
	return exitSuccess
}

func executeConfigureRecovery(arguments []string, stderr io.Writer) int {
	flags := flag.NewFlagSet("configure-recovery", flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	installedPath := flags.String("installed", "", "installed executable")
	if err := flags.Parse(arguments); err != nil || *installedPath == "" || flags.NArg() != 0 {
		fmt.Fprintln(stderr, "invalid recovery configuration arguments")
		return exitInvalid
	}
	if err := update.ApplyRecoveryIntegration(*installedPath); err != nil {
		fmt.Fprintln(stderr, "agent update recovery configuration failed")
		return exitRuntime
	}
	return exitSuccess
}

func executeRecoverWatch(arguments []string, stderr io.Writer) int {
	flags := flag.NewFlagSet("recover-watch", flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	installedPath := flags.String("installed", "", "installed executable")
	waitPID := flags.Int("wait-pid", 0, "update helper process to wait for")
	if err := flags.Parse(arguments); err != nil || *installedPath == "" || *waitPID <= 0 || flags.NArg() != 0 {
		fmt.Fprintln(stderr, "invalid update recovery arguments")
		return exitInvalid
	}
	if err := update.PlatformWaitForProcessExit(*waitPID); err != nil {
		fmt.Fprintln(stderr, "agent update recovery wait failed")
		return exitRuntime
	}
	var recoveryErr error
	for attempt := 0; attempt < 5; attempt++ {
		recoveryErr = update.RecoverInterruptedAndEnsureService(*installedPath)
		if recoveryErr == nil {
			return exitSuccess
		}
		time.Sleep(time.Second)
	}
	fmt.Fprintln(stderr, "agent update recovery failed")
	return exitRuntime
}

func executeMigrate(arguments []string, stderr io.Writer) int {
	flags := flag.NewFlagSet("migrate", flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	sourceConfig := flags.String("source-config", "", "legacy config")
	sourceQueue := flags.String("source-queue", "", "legacy queue")
	serverConfig := flags.String("server-config", "", "staged server config")
	outputConfig := flags.String("output-config", "", "native config")
	outputQueue := flags.String("output-queue", "", "native queue")
	if err := flags.Parse(arguments); err != nil || *serverConfig == "" || *outputConfig == "" || *outputQueue == "" || flags.NArg() != 0 {
		fmt.Fprintln(stderr, "invalid migration arguments")
		return exitInvalid
	}
	_, err := migrate.Import(migrate.Request{
		SourceConfig:   *sourceConfig,
		SourceQueue:    *sourceQueue,
		ServerConfig:   *serverConfig,
		OutputConfig:   *outputConfig,
		OutputQueue:    *outputQueue,
		QuarantinePath: filepath.Join(filepath.Dir(*outputQueue), "quarantine.json"),
	})
	if err != nil {
		fmt.Fprintln(stderr, "migration failed")
		return exitRuntime
	}
	return exitSuccess
}

func executeConfigured(arguments []string, _ io.Writer, stderr io.Writer) int {
	command := arguments[0]
	if command == "run" {
		if executable, err := os.Executable(); err == nil {
			_ = update.PlatformEnsureRecoveryIntegration(executable)
		}
	}
	flags := flag.NewFlagSet(command, flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	configPath := flags.String("config", "", "configuration file")
	requireDelivery := flags.Bool("require-delivery", false, "require accepted delivery")
	checkServer := flags.Bool("server", false, "check authenticated server configuration")
	if err := flags.Parse(arguments[1:]); err != nil || *configPath == "" || flags.NArg() != 0 ||
		(command != "once" && *requireDelivery) || (command != "check" && *checkServer) {
		fmt.Fprintln(stderr, "invalid command arguments")
		return exitInvalid
	}
	configuration, _, err := config.Load(*configPath)
	if err != nil {
		fmt.Fprintln(stderr, "invalid configuration")
		return exitInvalid
	}
	persistentQueue, err := queue.Open(configuration.QueuePath, configuration.QueueLimit)
	if err != nil {
		fmt.Fprintln(stderr, "queue unavailable")
		return exitRuntime
	}
	api := transport.New(configuration)
	if command == "check" {
		// Construction itself is deliberately side-effect free. Collection is
		// reserved for run/once so installation preflight never emits metrics.
		_ = collector.New()
		if *checkServer {
			remote, err := api.PullConfig(context.Background())
			if err != nil {
				fmt.Fprintf(stderr, "server check failed (%s): %s\n", diagnostic.Classify(err), diagnostic.SafeMessage(err))
				return exitPending
			}
			updated, ok := config.ApplyRemote(configuration, remote)
			if !ok || !updated.Enabled {
				fmt.Fprintln(stderr, "agent disabled by server")
				return exitPending
			}
		}
		return exitSuccess
	}
	agentRunner, err := runner.New(runner.Dependencies{
		Queue:     persistentQueue,
		API:       api,
		Collector: collector.New(),
		Probes:    probe.NewHTTPExecutor(),
		Config:    configuration,
		Version:   buildinfo.Version,
		Commit:    buildinfo.Commit,
		Artifact:  buildinfo.Artifact,
		Now:       now,
		SampleID:  protocol.NewSampleID,
		Updater: update.Manager{
			Store: update.NewStore(configuration.QueuePath),
			Downloader: update.Downloader{
				ConfigURL: configuration.ConfigURL,
				Artifact:  buildinfo.Artifact,
			},
			InstalledVersion: buildinfo.Version,
			Artifact:         buildinfo.Artifact,
			Handoff: func(requestPath string) error {
				return update.PlatformHandoff(requestPath, *configPath)
			},
		},
	})
	if err != nil {
		fmt.Fprintln(stderr, "agent initialization failed")
		return exitRuntime
	}
	if command == "once" {
		err = agentRunner.Once(context.Background(), *requireDelivery)
	} else {
		err = runner.RunService(context.Background(), agentRunner)
	}
	if err == nil {
		return exitSuccess
	}
	if errors.Is(err, runner.ErrDisabled) {
		fmt.Fprintln(stderr, "agent disabled by server")
		return exitPending
	}
	if errors.Is(err, runner.ErrAuthentication) {
		fmt.Fprintf(stderr, "authentication failed (%s): %s\n", diagnostic.Classify(err), diagnostic.SafeMessage(err))
		return exitPending
	}
	if errors.Is(err, runner.ErrDeliveryPending) {
		fmt.Fprintf(stderr, "delivery pending (%s): %s\n", diagnostic.Classify(err), diagnostic.SafeMessage(err))
		return exitPending
	}
	if diagnostic.IsDeliveryPending(err) {
		fmt.Fprintf(stderr, "delivery pending (%s): %s\n", diagnostic.Classify(err), diagnostic.SafeMessage(err))
		return exitPending
	}
	if errors.Is(err, context.Canceled) {
		return exitSuccess
	}
	fmt.Fprintf(stderr, "agent runtime failed (%s): %s\n", diagnostic.Classify(err), diagnostic.SafeMessage(err))
	return exitRuntime
}

func now() time.Time { return time.Now() }
