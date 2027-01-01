package update

import (
	"errors"
	"fmt"
	"io"
	"os"
)

func createExecutableBackup(installed, backup string, replaceFile func(string, string) error) error {
	info, err := os.Lstat(installed)
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() {
		return errors.New("installed agent is not a regular file")
	}
	temporary := backup + ".tmp"
	if err := os.Remove(temporary); err != nil && !os.IsNotExist(err) {
		return err
	}
	if err := os.Link(installed, temporary); err != nil {
		if err := copyExecutableFile(installed, temporary, info.Mode().Perm()); err != nil {
			return err
		}
	}
	cleanup := true
	defer func() {
		if cleanup {
			_ = os.Remove(temporary)
		}
	}()
	// A hard link shares the already durable installed file; a fallback copy
	// has already been synced by copyExecutableFile. The atomic rename below
	// syncs the directory on Unix and is write-through on Windows.
	if err := replaceFile(temporary, backup); err != nil {
		return err
	}
	cleanup = false
	return nil
}

func restoreExecutableFromBackup(installed, backup, expectedSHA string, replaceFile func(string, string) error) error {
	info, err := os.Lstat(backup)
	if err != nil {
		return fmt.Errorf("read previous backup: %w", err)
	}
	if !info.Mode().IsRegular() {
		return errors.New("previous backup is not a regular file")
	}
	if err := verifyDigest(backup, expectedSHA); err != nil {
		return fmt.Errorf("verify previous backup: %w", err)
	}
	temporary := replacementPath(installed, ".restore")
	if err := os.Remove(temporary); err != nil && !os.IsNotExist(err) {
		return err
	}
	if err := os.Link(backup, temporary); err != nil {
		if err := copyExecutableFile(backup, temporary, info.Mode().Perm()); err != nil {
			return fmt.Errorf("stage previous backup: %w", err)
		}
	}
	cleanup := true
	defer func() {
		if cleanup {
			_ = os.Remove(temporary)
		}
	}()
	if err := replaceFile(temporary, installed); err != nil {
		return fmt.Errorf("replace installed agent: %w", err)
	}
	cleanup = false
	if err := verifyDigest(installed, expectedSHA); err != nil {
		return fmt.Errorf("verify restored agent: %w", err)
	}
	return nil
}

func copyExecutableFile(source, destination string, mode os.FileMode) error {
	input, err := os.Open(source)
	if err != nil {
		return fmt.Errorf("open source executable: %w", err)
	}
	defer input.Close()
	output, err := os.OpenFile(destination, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0600)
	if err != nil {
		return fmt.Errorf("create executable copy: %w", err)
	}
	cleanup := true
	defer func() {
		_ = output.Close()
		if cleanup {
			_ = os.Remove(destination)
		}
	}()
	if _, err := io.Copy(output, input); err != nil {
		return fmt.Errorf("copy executable: %w", err)
	}
	if err := output.Chmod(mode); err != nil {
		return fmt.Errorf("set executable mode: %w", err)
	}
	if err := output.Sync(); err != nil {
		return fmt.Errorf("sync executable copy: %w", err)
	}
	if err := output.Close(); err != nil {
		return fmt.Errorf("close executable copy: %w", err)
	}
	cleanup = false
	return nil
}

func cleanupReplaceTemps(installed string) {
	for _, suffix := range []string{".previous.tmp", ".restore"} {
		_ = os.Remove(replacementPath(installed, suffix))
	}
}

func recoverInterruptedReplace(installed string, tx replaceTransaction, replaceFile func(string, string) error) error {
	if digest, err := fileSHA256(installed); err == nil && digest == tx.PreviousSHA256 {
		return nil
	}
	return restoreExecutableFromBackup(installed, replaceBackupPath(installed), tx.PreviousSHA256, replaceFile)
}
