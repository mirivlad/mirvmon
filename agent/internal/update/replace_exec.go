package update

import (
	"errors"
	"fmt"
	"os"
)

type replaceHooks struct {
	point       func(string) error
	replaceFile func(string, string) error
}

func replaceExecutable(staged, installed string, beforeReplace, restart, confirm, beforeRestore func() error) error {
	return replaceExecutableWithHooks(staged, installed, beforeReplace, restart, confirm, beforeRestore, replaceHooks{})
}

func replaceExecutableWithHooks(
	staged, installed string,
	beforeReplace, restart, confirm, beforeRestore func() error,
	hooks replaceHooks,
) error {
	replaceFile := hooks.replaceFile
	if replaceFile == nil {
		replaceFile = platformReplaceFile
	}
	point := func(name string) error {
		if hooks.point == nil {
			return nil
		}
		return hooks.point(name)
	}
	restartService := func() error {
		if restart == nil {
			return nil
		}
		return restart()
	}
	failFresh := func(cause error) error {
		if restartErr := restartService(); restartErr != nil {
			return errors.Join(cause, fmt.Errorf("restart installed agent: %w", restartErr))
		}
		return cause
	}

	txPath := replaceTransactionPath(installed)
	backup := replaceBackupPath(installed)
	tx, hasTransaction, err := readReplaceTransaction(txPath)
	if err != nil {
		return fmt.Errorf("read update transaction: %w", err)
	}
	stopped := false
	if hasTransaction && tx.State == replaceStateCommitted {
		if err := verifyDigest(installed, tx.TargetSHA256); err == nil {
			if err := removeReplaceTransaction(txPath); err != nil {
				return fmt.Errorf("clean committed update transaction: %w", err)
			}
			hasTransaction = false
		}
	}
	if hasTransaction {
		if beforeReplace != nil {
			if err := beforeReplace(); err != nil {
				return fmt.Errorf("stop installed agent for update recovery: %w", err)
			}
			stopped = true
		}
		if err := recoverInterruptedReplace(installed, tx, replaceFile); err != nil {
			return fmt.Errorf("recover interrupted update: %w", err)
		}
		if err := removeReplaceTransaction(txPath); err != nil {
			if restartErr := restartService(); restartErr != nil {
				return errors.Join(
					fmt.Errorf("complete update recovery: %w", err),
					fmt.Errorf("restart previous agent service: %w", restartErr),
				)
			}
			return fmt.Errorf("complete update recovery: %w", err)
		}
		cleanupReplaceTemps(installed)
		if err := point("after-recovery"); err != nil {
			return err
		}
	}

	if !stopped && beforeReplace != nil {
		if err := beforeReplace(); err != nil {
			return fmt.Errorf("stop installed agent: %w", err)
		}
	}
	if err := point("after-stop"); err != nil {
		return err
	}

	oldHash, err := fileSHA256(installed)
	if err != nil {
		if backupHash, backupErr := fileSHA256(backup); backupErr == nil {
			if restoreErr := restoreExecutableFromBackup(installed, backup, backupHash, replaceFile); restoreErr == nil {
				oldHash, err = fileSHA256(installed)
			} else {
				err = errors.Join(err, fmt.Errorf("restore previous backup: %w", restoreErr))
			}
		}
	}
	if err != nil {
		return failFresh(fmt.Errorf("read installed agent: %w", err))
	}

	stagedInfo, err := os.Lstat(staged)
	if err != nil {
		return failFresh(fmt.Errorf("validate staged update: %w", err))
	}
	if !stagedInfo.Mode().IsRegular() {
		return failFresh(errors.New("staged update is not a regular file"))
	}
	newHash, err := fileSHA256(staged)
	if err != nil {
		return failFresh(fmt.Errorf("read staged update: %w", err))
	}
	if err := os.Chmod(staged, 0755); err != nil {
		return failFresh(fmt.Errorf("make staged update executable: %w", err))
	}
	if err := platformSyncFile(staged); err != nil {
		return failFresh(fmt.Errorf("sync staged update: %w", err))
	}
	if err := createExecutableBackup(installed, backup, replaceFile); err != nil {
		return failFresh(fmt.Errorf("back up installed agent: %w", err))
	}
	if err := point("after-backup"); err != nil {
		return err
	}

	tx = replaceTransaction{
		Version:        1,
		State:          replaceStatePrepared,
		PreviousSHA256: oldHash,
		TargetSHA256:   newHash,
	}
	if err := writeReplaceTransaction(txPath, tx); err != nil {
		return failFresh(fmt.Errorf("record update transaction: %w", err))
	}
	if err := point("after-transaction"); err != nil {
		return err
	}
	if err := point("before-replace"); err != nil {
		return err
	}
	if err := replaceFile(staged, installed); err != nil {
		replaceErr := fmt.Errorf("replace installed agent: %w", err)
		digest, hashErr := fileSHA256(installed)
		switch {
		case hashErr == nil && digest == newHash:
			// The rename may have succeeded before a durable-sync error;
			// restore the previous binary instead of assuming it is unchanged.
			return rollbackReplace(installed, tx, txPath, replaceErr, beforeRestore, restartService, replaceFile, point)
		case hashErr == nil && digest == oldHash:
			var errs []error
			errs = append(errs, replaceErr)
			if txErr := removeReplaceTransaction(txPath); txErr != nil {
				errs = append(errs, fmt.Errorf("clean update transaction: %w", txErr))
			}
			if restartErr := restartService(); restartErr != nil {
				errs = append(errs, fmt.Errorf("restart installed agent: %w", restartErr))
			}
			cleanupReplaceTemps(installed)
			return errors.Join(errs...)
		default:
			// Leave the transaction journal for recovery; the installed file
			// is in an unexpected state.
			if hashErr != nil {
				return errors.Join(replaceErr, fmt.Errorf("verify installed agent after failed replace: %w", hashErr))
			}
			return errors.Join(replaceErr, errors.New("installed agent checksum changed unexpectedly"))
		}
	}
	if err := point("after-replace"); err != nil {
		return err
	}
	if err := restartService(); err != nil {
		return rollbackReplace(installed, tx, txPath, err, beforeRestore, restartService, replaceFile, point)
	}
	if err := point("after-restart"); err != nil {
		return err
	}
	if confirm != nil {
		if err := confirm(); err != nil {
			return rollbackReplace(installed, tx, txPath, err, beforeRestore, restartService, replaceFile, point)
		}
	}
	if err := point("after-confirm"); err != nil {
		return err
	}
	tx.State = replaceStateCommitted
	if err := writeReplaceTransaction(txPath, tx); err != nil {
		return rollbackReplace(installed, tx, txPath, fmt.Errorf("record update commit: %w", err), beforeRestore, restartService, replaceFile, point)
	}
	if err := point("after-commit"); err != nil {
		return err
	}
	if err := removeReplaceTransaction(txPath); err != nil {
		return fmt.Errorf("complete update transaction: %w", err)
	}
	cleanupReplaceTemps(installed)
	return nil
}

func rollbackReplace(
	installed string,
	tx replaceTransaction,
	txPath string,
	cause error,
	beforeRestore func() error,
	restart func() error,
	replaceFile func(string, string) error,
	point func(string) error,
) error {
	backup := replaceBackupPath(installed)
	errs := []error{cause}
	if beforeRestore != nil {
		if err := beforeRestore(); err != nil {
			errs = append(errs, fmt.Errorf("stop target agent: %w", err))
		}
	}
	if err := point("before-restore-file"); err != nil {
		errs = append(errs, err)
		return joinErrors(errs)
	}
	if err := restoreExecutableFromBackup(installed, backup, tx.PreviousSHA256, replaceFile); err != nil {
		errs = append(errs, fmt.Errorf("restore previous agent file: %w", err))
		return joinErrors(errs)
	}
	if err := point("after-restore-file"); err != nil {
		errs = append(errs, err)
		return joinErrors(errs)
	}
	if err := removeReplaceTransaction(txPath); err != nil {
		errs = append(errs, fmt.Errorf("complete rollback transaction: %w", err))
	}
	if err := restart(); err != nil {
		errs = append(errs, fmt.Errorf("restart previous agent service: %w", err))
	}
	cleanupReplaceTemps(installed)
	return joinErrors(errs)
}

func joinErrors(errs []error) error {
	if len(errs) == 1 {
		return errs[0]
	}
	return errors.Join(errs...)
}
