//go:build windows

package update

import (
	"fmt"
	"os"
	"path/filepath"
	"syscall"
	"unsafe"
)

const (
	moveFileReplaceExisting = 0x1
	moveFileWriteThrough    = 0x8
)

var moveFileExW = syscall.NewLazyDLL("kernel32.dll").NewProc("MoveFileExW")

// platformReplaceFile atomically replaces destination with source using a
// write-through MoveFileEx call so a power loss cannot leave a partially
// published executable or a missing destination.
func platformReplaceFile(source, destination string) error {
	from, err := syscall.UTF16PtrFromString(source)
	if err != nil {
		return fmt.Errorf("encode source path: %w", err)
	}
	to, err := syscall.UTF16PtrFromString(destination)
	if err != nil {
		return fmt.Errorf("encode destination path: %w", err)
	}
	result, _, callErr := moveFileExW.Call(
		uintptr(unsafe.Pointer(from)),
		uintptr(unsafe.Pointer(to)),
		moveFileReplaceExisting|moveFileWriteThrough,
	)
	if result == 0 {
		return fmt.Errorf("replace %s: %w", filepath.Base(destination), callErr)
	}
	return nil
}

// platformSyncDirectory is a no-op on Windows: platformReplaceFile uses
// MOVEFILE_WRITE_THROUGH, and directory handles are not fsync-able here.
func platformSyncDirectory(string) error { return nil }

func platformSyncFile(path string) error {
	file, err := os.OpenFile(path, os.O_RDWR, 0)
	if err != nil {
		return err
	}
	defer file.Close()
	return file.Sync()
}
