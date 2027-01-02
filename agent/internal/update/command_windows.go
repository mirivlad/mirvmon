//go:build windows

package update

import (
	"errors"
	"os"
	"os/exec"
	"sync/atomic"
	"syscall"
	"unsafe"

	"golang.org/x/sys/windows"
)

type boundedCommand struct {
	command *exec.Cmd
	cleanup bool
	job     uintptr
}

func prepareBoundedCommand(command *exec.Cmd, cleanupDescendants bool) *boundedCommand {
	handle := &boundedCommand{command: command, cleanup: cleanupDescendants}
	command.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	if cleanupDescendants {
		command.Cancel = func() error {
			job := windows.Handle(atomic.LoadUintptr(&handle.job))
			if job != 0 {
				if err := windows.TerminateJobObject(job, 1); err == nil {
					return nil
				}
			}
			if command.Process == nil {
				return os.ErrProcessDone
			}
			err := command.Process.Kill()
			if errors.Is(err, os.ErrProcessDone) {
				return os.ErrProcessDone
			}
			return err
		}
	}
	return handle
}

func startBoundedCommand(command *exec.Cmd, handle *boundedCommand) error {
	if err := command.Start(); err != nil {
		return err
	}
	if handle == nil || !handle.cleanup {
		return nil
	}
	job, err := windows.CreateJobObject(nil, nil)
	if err != nil {
		return nil
	}
	var information windows.JOBOBJECT_EXTENDED_LIMIT_INFORMATION
	information.BasicLimitInformation.LimitFlags = windows.JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE
	if _, err := windows.SetInformationJobObject(
		job,
		windows.JobObjectExtendedLimitInformation,
		uintptr(unsafe.Pointer(&information)),
		uint32(unsafe.Sizeof(information)),
	); err != nil {
		_ = windows.CloseHandle(job)
		return nil
	}
	process, err := windows.OpenProcess(windows.PROCESS_SET_QUOTA|windows.PROCESS_TERMINATE, false, uint32(command.Process.Pid))
	if err != nil {
		_ = windows.CloseHandle(job)
		return nil
	}
	defer windows.CloseHandle(process)
	if err := windows.AssignProcessToJobObject(job, process); err != nil {
		_ = windows.CloseHandle(job)
		return nil
	}
	atomic.StoreUintptr(&handle.job, uintptr(job))
	return nil
}

func finishBoundedCommand(handle *boundedCommand) {
	if handle == nil || !handle.cleanup {
		return
	}
	job := windows.Handle(atomic.SwapUintptr(&handle.job, 0))
	if job != 0 {
		_ = windows.CloseHandle(job)
	}
}
