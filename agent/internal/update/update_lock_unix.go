//go:build !windows

package update

import (
	"errors"
	"os"
	"syscall"
)

type updateLockHandle struct {
	file *os.File
}

func tryLockUpdateFile(path string) (*updateLockHandle, bool, error) {
	if info, err := os.Lstat(path); err == nil && !info.Mode().IsRegular() {
		return nil, false, errors.New("update lock is not a regular file")
	}
	file, err := os.OpenFile(path, os.O_CREATE|os.O_RDWR, 0600)
	if err != nil {
		return nil, false, err
	}
	if err := file.Chmod(0600); err != nil {
		_ = file.Close()
		return nil, false, err
	}
	if err := syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		_ = file.Close()
		if errors.Is(err, syscall.EWOULDBLOCK) || errors.Is(err, syscall.EAGAIN) {
			return nil, false, nil
		}
		return nil, false, err
	}
	return &updateLockHandle{file: file}, true, nil
}

func (handle *updateLockHandle) unlock() error {
	err := syscall.Flock(int(handle.file.Fd()), syscall.LOCK_UN)
	closeErr := handle.file.Close()
	if err != nil {
		return err
	}
	return closeErr
}
