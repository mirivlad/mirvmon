//go:build !windows

package update

import (
	"errors"
	"os"
	"os/exec"
	"syscall"
)

type boundedCommand struct {
	process *os.Process
	cleanup bool
}

func prepareBoundedCommand(command *exec.Cmd, cleanupDescendants bool) *boundedCommand {
	command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	command.Cancel = func() error {
		if command.Process == nil {
			return os.ErrProcessDone
		}
		err := syscall.Kill(-command.Process.Pid, syscall.SIGKILL)
		if errors.Is(err, syscall.ESRCH) {
			return os.ErrProcessDone
		}
		return err
	}
	return &boundedCommand{cleanup: cleanupDescendants}
}

func startBoundedCommand(command *exec.Cmd, handle *boundedCommand) error {
	if err := command.Start(); err != nil {
		return err
	}
	handle.process = command.Process
	return nil
}

func finishBoundedCommand(handle *boundedCommand) {
	if handle == nil || !handle.cleanup || handle.process == nil {
		return
	}
	_ = syscall.Kill(-handle.process.Pid, syscall.SIGKILL)
}
