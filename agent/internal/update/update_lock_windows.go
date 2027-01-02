//go:build windows

package update

import (
	"errors"
	"os"

	"golang.org/x/sys/windows"
)

type updateLockHandle struct {
	file       *os.File
	overlapped windows.Overlapped
}

func tryLockUpdateFile(path string) (*updateLockHandle, bool, error) {
	if info, err := os.Lstat(path); err == nil && !info.Mode().IsRegular() {
		return nil, false, errors.New("update lock is not a regular file")
	}
	file, err := os.OpenFile(path, os.O_CREATE|os.O_RDWR, 0600)
	if err != nil {
		return nil, false, err
	}
	handle := &updateLockHandle{file: file}
	err = windows.LockFileEx(
		windows.Handle(file.Fd()),
		windows.LOCKFILE_EXCLUSIVE_LOCK|windows.LOCKFILE_FAIL_IMMEDIATELY,
		0,
		1,
		0,
		&handle.overlapped,
	)
	if err != nil {
		_ = file.Close()
		if errors.Is(err, windows.ERROR_LOCK_VIOLATION) || errors.Is(err, windows.ERROR_SHARING_VIOLATION) {
			return nil, false, nil
		}
		return nil, false, err
	}
	return handle, true, nil
}

func (handle *updateLockHandle) unlock() error {
	err := windows.UnlockFileEx(
		windows.Handle(handle.file.Fd()),
		0,
		1,
		0,
		&handle.overlapped,
	)
	closeErr := handle.file.Close()
	if err != nil {
		return err
	}
	return closeErr
}
