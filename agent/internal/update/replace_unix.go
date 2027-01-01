//go:build !windows

package update

import (
	"os"
	"path/filepath"
)

// platformReplaceFile atomically replaces destination with source. POSIX
// rename never exposes a missing destination and replaces an existing file in
// one directory entry update.
func platformReplaceFile(source, destination string) error {
	if err := os.Rename(source, destination); err != nil {
		return err
	}
	return platformSyncDirectory(filepath.Dir(destination))
}

func platformSyncDirectory(path string) error {
	directory, err := os.Open(path)
	if err != nil {
		return err
	}
	defer directory.Close()
	return directory.Sync()
}

func platformSyncFile(path string) error {
	file, err := os.OpenFile(path, os.O_RDWR, 0)
	if err != nil {
		return err
	}
	defer file.Close()
	return file.Sync()
}
