//go:build !windows

package update

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/mirivlad/mirvmon/agent/internal/atomicfile"
)

type linuxRecoveryLayout struct {
	unitDir    string
	initDir    string
	stateDir   string
	configPath string
}

var defaultLinuxRecovery = linuxRecoveryLayout{
	unitDir:    "/etc/systemd/system",
	initDir:    "/etc/init.d",
	stateDir:   "/var/lib/mirvmon-agent",
	configPath: "/etc/mirvmon-agent/config.json",
}

var linuxRecovery = defaultLinuxRecovery

var linuxSystemctl = func(timeout time.Duration, arguments ...string) error {
	return runCommandWithTimeout(timeout, "systemctl", arguments...)
}

var linuxSystemdRun = func(timeout time.Duration, arguments ...string) error {
	return runCommandWithTimeout(timeout, "systemd-run", arguments...)
}

var linuxInitRunner = func(timeout time.Duration, name string, arguments ...string) error {
	return runCommandWithTimeout(timeout, name, arguments...)
}

func ConfigureServiceRecovery(installedPath string) error {
	if linuxRecovery == defaultLinuxRecovery && os.Geteuid() != 0 {
		return os.ErrPermission
	}
	if detectSystemd() {
		err := applySystemdRecoveryIntegration(installedPath)
		if err == nil {
			return nil
		}
		helper := RecoveryHelperPath(installedPath)
		info, statErr := os.Stat(helper)
		if statErr != nil || !info.Mode().IsRegular() {
			return err
		}
		unit := fmt.Sprintf("mirvmon-agent-recovery-migrate-%d", os.Getpid())
		migrationErr := linuxSystemdRun(
			serviceCommandTimeout,
			"--quiet", "--wait", "--collect", "--unit="+unit,
			helper, "configure-recovery", "--installed", installedPath,
		)
		if migrationErr != nil {
			return errors.Join(err, fmt.Errorf("privileged recovery migration failed: %w", migrationErr))
		}
		return verifySystemdRecoveryIntegration(installedPath)
	}
	return applySysVRecoveryIntegration(installedPath)
}

func ApplyRecoveryIntegration(installedPath string) error {
	if linuxRecovery == defaultLinuxRecovery && os.Geteuid() != 0 {
		return os.ErrPermission
	}
	if err := EnsureRecoveryHelper(installedPath); err != nil {
		return err
	}
	if detectSystemd() {
		return applySystemdRecoveryIntegration(installedPath)
	}
	return applySysVRecoveryIntegration(installedPath)
}

func applySystemdRecoveryIntegration(installedPath string) error {
	if err := EnsureRecoveryHelper(installedPath); err != nil {
		return err
	}
	launcher := filepath.Join(filepath.Dir(installedPath), "mirvmon-agent-update-launch")
	if _, err := writeIntegrationFile(launcher, launchScript(installedPath), 0755); err != nil {
		return err
	}
	updateUnit := filepath.Join(linuxRecovery.unitDir, "mirvmon-agent-update.service")
	updateChanged, err := writeIntegrationFile(updateUnit, systemdUpdateUnit(installedPath), 0644)
	if err != nil {
		return err
	}
	recoveryUnit := filepath.Join(linuxRecovery.unitDir, "mirvmon-agent-recovery.service")
	recoveryChanged, err := writeIntegrationFile(recoveryUnit, systemdRecoveryUnit(installedPath), 0644)
	if err != nil {
		return err
	}
	if linuxSystemctl == nil {
		return nil
	}
	if updateChanged || recoveryChanged {
		if err := linuxSystemctl(serviceCommandTimeout, "daemon-reload"); err != nil {
			return err
		}
	}
	link := filepath.Join(linuxRecovery.unitDir, "multi-user.target.wants", "mirvmon-agent-recovery.service")
	if _, err := os.Lstat(link); os.IsNotExist(err) {
		if err := linuxSystemctl(serviceCommandTimeout, "enable", "mirvmon-agent-recovery.service"); err != nil {
			return err
		}
	} else if err != nil {
		return err
	}
	return nil
}

func verifySystemdRecoveryIntegration(installedPath string) error {
	launcher := filepath.Join(filepath.Dir(installedPath), "mirvmon-agent-update-launch")
	if contents, err := os.ReadFile(launcher); err != nil || string(contents) != launchScript(installedPath) {
		return errors.New("recovery launcher was not installed")
	}
	unitDir := linuxRecovery.unitDir
	for name, expected := range map[string]string{
		"mirvmon-agent-update.service":   systemdUpdateUnit(installedPath),
		"mirvmon-agent-recovery.service": systemdRecoveryUnit(installedPath),
	} {
		contents, err := os.ReadFile(filepath.Join(unitDir, name))
		if err != nil || string(contents) != expected {
			return fmt.Errorf("recovery unit %s was not installed", name)
		}
	}
	link := filepath.Join(unitDir, "multi-user.target.wants", "mirvmon-agent-recovery.service")
	if _, err := os.Lstat(link); err != nil {
		return fmt.Errorf("recovery boot unit is not enabled: %w", err)
	}
	return nil
}

func applySysVRecoveryIntegration(installedPath string) error {
	if err := EnsureRecoveryHelper(installedPath); err != nil {
		return err
	}
	script := filepath.Join(linuxRecovery.initDir, "mirvmon-agent-updater")
	changed, err := writeIntegrationFile(script, sysVUpdaterScript(installedPath), 0755)
	if err != nil {
		return err
	}
	if changed && linuxInitRunner != nil {
		if err := linuxInitRunner(serviceCommandTimeout, script, "restart"); err != nil {
			return fmt.Errorf("restart SysV updater watcher: %w", err)
		}
	}
	return nil
}

func writeIntegrationFile(path, content string, mode os.FileMode) (bool, error) {
	if existing, err := os.ReadFile(path); err == nil {
		if string(existing) == content {
			info, statErr := os.Stat(path)
			if statErr != nil {
				return false, statErr
			}
			if info.Mode().Perm() != mode {
				if chmodErr := os.Chmod(path, mode); chmodErr != nil {
					return false, chmodErr
				}
			}
			return false, nil
		}
	} else if !os.IsNotExist(err) {
		return false, err
	}
	if err := atomicfile.Write(path, []byte(content), mode); err != nil {
		return false, err
	}
	return true, nil
}

func launchScript(installedPath string) string {
	helper := RecoveryHelperPath(installedPath)
	request := filepath.Join(linuxRecovery.stateDir, "update-request.json")
	return fmt.Sprintf(`#!/bin/sh
set -eu
INSTALLED=%s
RECOVERY=%s
if [ -x "$RECOVERY" ]; then
    "$RECOVERY" recover-update --installed "$INSTALLED"
elif [ -x "$INSTALLED" ]; then
    "$INSTALLED" recover-update --installed "$INSTALLED"
fi
if [ ! -f %s ]; then
    exit 0
fi
exec "$INSTALLED" apply-update --config %s --request %s --installed "$INSTALLED"
`, shellDoubleQuote(installedPath), shellDoubleQuote(helper), shellDoubleQuote(request),
		shellDoubleQuote(linuxRecovery.configPath), shellDoubleQuote(request))
}

func systemdUpdateUnit(installedPath string) string {
	installDir := filepath.Dir(installedPath)
	launcher := filepath.Join(installDir, "mirvmon-agent-update-launch")
	return fmt.Sprintf(`[Unit]
Description=Apply a verified MirvMon agent update
After=network-online.target
Wants=network-online.target
StartLimitIntervalSec=60
StartLimitBurst=5

[Service]
Type=oneshot
User=root
Group=root
WorkingDirectory=%s
ExecStart=%s
Restart=on-failure
RestartSec=2
NoNewPrivileges=true
PrivateTmp=true
ReadOnlyDirectories=/
ReadWriteDirectories=%s %s
`, linuxRecovery.stateDir, launcher, installDir, linuxRecovery.stateDir)
}

func systemdRecoveryUnit(installedPath string) string {
	installDir := filepath.Dir(installedPath)
	helper := RecoveryHelperPath(installedPath)
	journal := replaceTransactionPath(installedPath)
	return fmt.Sprintf(`[Unit]
Description=Recover interrupted MirvMon agent update
After=local-fs.target
ConditionPathExists=%s

[Service]
Type=oneshot
User=root
Group=root
ExecStart=%s recover-update --installed %s
Restart=on-failure
RestartSec=5
NoNewPrivileges=true
PrivateTmp=true
ReadOnlyDirectories=/
ReadWriteDirectories=%s %s

[Install]
WantedBy=multi-user.target
`, journal, helper, installedPath, installDir, linuxRecovery.stateDir)
}

func sysVUpdaterScript(installedPath string) string {
	helper := RecoveryHelperPath(installedPath)
	request := filepath.Join(linuxRecovery.stateDir, "update-request.json")
	journal := replaceTransactionPath(installedPath)
	loop := fmt.Sprintf("while :; do if [ -f %s ]; then %s recover-update --installed %s || true; fi; if [ ! -f %s ] && [ -f %s ]; then %s apply-update --config %s --request %s --installed %s || true; fi; sleep 2; done",
		journal, helper, installedPath,
		journal, request, installedPath,
		linuxRecovery.configPath, request, installedPath)
	return fmt.Sprintf(`#!/bin/sh
### BEGIN INIT INFO
# Provides:          mirvmon-agent-updater
# Required-Start:    $network $remote_fs mirvmon-agent
# Required-Stop:     $network $remote_fs
# Default-Start:     2 3 4 5
# Default-Stop:      0 1 6
# Short-Description: MirvMon privileged update watcher
### END INIT INFO

PATH=/sbin:/usr/sbin:/bin:/usr/bin
NAME=mirvmon-agent-updater
PIDFILE=/var/run/$NAME.pid
REQUEST=%s
DAEMON=%s
CONFIG=%s
[ ! -r /etc/default/mirvmon-agent ] || { set -a; . /etc/default/mirvmon-agent; set +a; }

is_running() {
    [ -f "$PIDFILE" ] || return 1
    pid=$(cat "$PIDFILE" 2>/dev/null || true)
    [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null
}

case "${1:-}" in
    start)
        is_running && exit 0
        start-stop-daemon --start --quiet --background --make-pidfile --pidfile "$PIDFILE" --startas /bin/sh -- -c '%s'
        sleep 1
        is_running || exit 1
        ;;
    stop)
        if is_running; then
            start-stop-daemon --stop --quiet --retry=TERM/10/KILL/5 --pidfile "$PIDFILE" || true
        fi
        rm -f "$PIDFILE"
        ;;
    restart|force-reload)
        "$0" stop
        "$0" start
        ;;
    status)
        if is_running; then
            echo "$NAME is running"
            exit 0
        fi
        echo "$NAME is not running"
        exit 3
        ;;
    *)
        echo "Usage: $0 {start|stop|restart|force-reload|status}" >&2
        exit 2
        ;;
esac
exit 0
`, request, installedPath, linuxRecovery.configPath, loop)
}

func shellDoubleQuote(value string) string {
	replacer := strings.NewReplacer(`\`, `\\`, `"`, `\"`, `$`, `\$`, "`", "\\`")
	return `"` + replacer.Replace(value) + `"`
}
