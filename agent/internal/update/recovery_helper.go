package update

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
)

// RecoveryHelperPath is the stable trusted helper location beside the
// installed executable. It survives self-updates and can recover an
// interrupted transaction even when the installed target cannot run.
func RecoveryHelperPath(installedPath string) string {
	extension := filepath.Ext(installedPath)
	if extension == "" {
		return installedPath + "-recovery"
	}
	return strings.TrimSuffix(installedPath, extension) + "-recovery" + extension
}

// EnsureRecoveryHelper installs the currently running trusted executable as
// the stable recovery helper when the helper is not present yet.
func EnsureRecoveryHelper(installedPath string) error {
	source, err := os.Executable()
	if err != nil {
		return fmt.Errorf("locate recovery helper source: %w", err)
	}
	return ensureRecoveryHelperFrom(installedPath, source)
}

func ensureRecoveryHelperFrom(installedPath, source string) error {
	helper := RecoveryHelperPath(installedPath)
	info, err := os.Lstat(helper)
	if err == nil {
		if !info.Mode().IsRegular() {
			return errors.New("update recovery helper is not a regular file")
		}
		if runtime.GOOS != "windows" && (info.Mode().Perm()&0111 == 0 || info.Mode().Perm()&0022 != 0) {
			return errors.New("update recovery helper has unsafe permissions")
		}
		return nil
	}
	if !os.IsNotExist(err) {
		return fmt.Errorf("inspect update recovery helper: %w", err)
	}
	source = filepath.Clean(source)
	if source == filepath.Clean(helper) {
		return errors.New("update recovery helper source is the helper itself")
	}
	expected, err := fileSHA256(source)
	if err != nil {
		return fmt.Errorf("read recovery helper source: %w", err)
	}
	temporary := helper + ".tmp"
	if err := os.Remove(temporary); err != nil && !os.IsNotExist(err) {
		return err
	}
	cleanup := true
	defer func() {
		if cleanup {
			_ = os.Remove(temporary)
		}
	}()
	if err := copyExecutableFile(source, temporary, 0755); err != nil {
		return fmt.Errorf("copy update recovery helper: %w", err)
	}
	if err := verifyDigest(temporary, expected); err != nil {
		return fmt.Errorf("verify update recovery helper copy: %w", err)
	}
	if err := platformReplaceFile(temporary, helper); err != nil {
		return fmt.Errorf("publish update recovery helper: %w", err)
	}
	cleanup = false
	return nil
}
