//go:build windows

package update

import (
	"errors"
	"fmt"
	"time"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/svc"
	"golang.org/x/sys/windows/svc/mgr"
)

func platformApply(staged, installed string, parentPID int, targetVersion, healthPath string) error {
	if err := waitForParent(parentPID); err != nil {
		return err
	}
	return replaceExecutable(staged, installed, platformService.stop, platformService.restart, func() error {
		return waitForTargetHealth(healthPath, targetVersion, healthCheckTimeout)
	}, platformService.stop)
}

func platformServiceOperations() serviceOperations {
	return serviceOperations{
		stop:    stopService,
		restart: platformRestartAgent,
		ensure:  platformEnsureService,
	}
}

func platformRestartAgent() error {
	if err := stopService(); err != nil {
		return err
	}
	return startService()
}

func platformEnsureService() error {
	manager, service, err := openAgentService()
	if err != nil {
		return err
	}
	defer manager.Disconnect()
	defer service.Close()
	status, err := service.Query()
	if err != nil {
		return err
	}
	if status.State == svc.Running {
		return nil
	}
	return startService()
}

// PlatformRecoverHandoff restarts the unchanged Windows service if the helper
// cannot authorize an update after the service process has begun exiting.
func PlatformRecoverHandoff(parentPID int) error {
	if err := waitForParent(parentPID); err != nil {
		return err
	}
	return startService()
}

func PlatformWaitForProcessExit(pid int) error {
	if pid <= 0 {
		return nil
	}
	handle, err := windows.OpenProcess(windows.SYNCHRONIZE, false, uint32(pid))
	if err != nil {
		return nil
	}
	defer windows.CloseHandle(handle)
	status, waitErr := windows.WaitForSingleObject(handle, 0xFFFFFFFF)
	if waitErr != nil || (status != windows.WAIT_OBJECT_0 && status != windows.WAIT_ABANDONED) {
		return errors.New("wait for update helper failed")
	}
	return nil
}

func waitForParent(parentPID int) error {
	if parentPID <= 0 {
		return nil
	}
	handle, err := windows.OpenProcess(windows.SYNCHRONIZE, false, uint32(parentPID))
	if err != nil {
		return nil
	}
	defer windows.CloseHandle(handle)
	status, waitErr := windows.WaitForSingleObject(handle, uint32(serviceCommandTimeout/time.Millisecond))
	if waitErr != nil || status == uint32(windows.WAIT_TIMEOUT) {
		return errors.New("agent service did not stop")
	}
	return nil
}

func openAgentService() (*mgr.Mgr, *mgr.Service, error) {
	manager, err := mgr.Connect()
	if err != nil {
		return nil, nil, err
	}
	service, err := manager.OpenService("MirvMonAgent")
	if err != nil {
		manager.Disconnect()
		return nil, nil, err
	}
	return manager, service, nil
}

func startService() error {
	manager, service, err := openAgentService()
	if err != nil {
		return err
	}
	defer manager.Disconnect()
	defer service.Close()
	status, err := service.Query()
	if err != nil {
		return err
	}
	if status.State == svc.Running {
		return nil
	}
	if err := service.Start(); err != nil && !errors.Is(err, windows.ERROR_SERVICE_ALREADY_RUNNING) {
		return err
	}
	return waitServiceRunning(service)
}

func waitServiceRunning(service *mgr.Service) error {
	deadline := time.Now().Add(serviceCommandTimeout)
	for {
		status, err := service.Query()
		if err != nil {
			return err
		}
		if status.State == svc.Running {
			return nil
		}
		if !time.Now().Before(deadline) {
			return fmt.Errorf("agent service did not reach running state (state=%d)", status.State)
		}
		time.Sleep(250 * time.Millisecond)
	}
}

func stopService() error {
	manager, service, err := openAgentService()
	if err != nil {
		return err
	}
	defer manager.Disconnect()
	defer service.Close()
	status, err := service.Query()
	if err != nil || status.State == svc.Stopped {
		return err
	}
	if status.State != svc.StopPending {
		if _, err := service.Control(svc.Stop); err != nil &&
			!errors.Is(err, windows.ERROR_SERVICE_NOT_ACTIVE) &&
			!errors.Is(err, windows.ERROR_SERVICE_CANNOT_ACCEPT_CTRL) {
			return err
		}
	}
	deadline := time.Now().Add(serviceCommandTimeout)
	for {
		status, err = service.Query()
		if err != nil {
			return err
		}
		if status.State == svc.Stopped {
			return nil
		}
		if !time.Now().Before(deadline) {
			return errors.New("agent service did not stop")
		}
		time.Sleep(250 * time.Millisecond)
	}
}
