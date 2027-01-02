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

var replacePointHook func(string) error

func replaceExecutable(staged, installed string, beforeReplace, restart, confirm, beforeRestore func() error) error {
	return replaceExecutableWithHooks(staged, installed, beforeReplace, restart, confirm, beforeRestore, replaceHooks{point: replacePointHook})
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

	txPath := replaceTransactionPath(installed)
	backup := replaceBackupPath(installed)
	tx, hasTransaction, err := readReplaceTransaction(txPath)
	if err != nil {
		return fmt.Errorf("read update transaction: %w", err)
	}
	if hasTransaction {
		ops := serviceOperations{stop: beforeReplace, restart: restart}
		if err := recoverTransactionFilesAndService(installed, txPath, tx, replaceFile, ops); err != nil {
			return err
		}
		if err := point("after-recovery"); err != nil {
			return err
		}
	} else if _, statErr := os.Stat(installed); os.IsNotExist(statErr) {
		if err := recoverLegacyBackupWithService(installed, txPath, replaceFile, beforeReplace, restartService); err != nil {
			return err
		}
	}

	oldHash, err := fileSHA256(installed)
	if err != nil {
		return failFreshInstalled(fmt.Errorf("read installed agent: %w", err), beforeReplace, restartService)
	}
	stagedInfo, err := os.Lstat(staged)
	if err != nil {
		return fmt.Errorf("validate staged update: %w", err)
	}
	if !stagedInfo.Mode().IsRegular() {
		return errors.New("staged update is not a regular file")
	}
	newHash, err := fileSHA256(staged)
	if err != nil {
		return fmt.Errorf("read staged update: %w", err)
	}
	if err := os.Chmod(staged, 0755); err != nil {
		return fmt.Errorf("make staged update executable: %w", err)
	}
	if err := platformSyncFile(staged); err != nil {
		return fmt.Errorf("sync staged update: %w", err)
	}

	tx = replaceTransaction{
		Version:        1,
		State:          replaceStatePrepared,
		PreviousSHA256: oldHash,
		TargetSHA256:   newHash,
	}
	if err := writeReplaceTransaction(txPath, tx); err != nil {
		return fmt.Errorf("record update transaction: %w", err)
	}
	if err := point("after-transaction"); err != nil {
		return err
	}
	if beforeReplace != nil {
		if err := beforeReplace(); err != nil {
			removeErr := removeReplaceTransaction(txPath)
			if removeErr != nil {
				return errors.Join(fmt.Errorf("stop installed agent: %w", err), fmt.Errorf("clean update transaction: %w", removeErr))
			}
			return fmt.Errorf("stop installed agent: %w", err)
		}
	}
	if err := point("after-stop"); err != nil {
		return err
	}
	if err := createExecutableBackup(installed, backup, replaceFile); err != nil {
		return abortFreshTransaction(fmt.Errorf("back up installed agent: %w", err), txPath, installed, restartService)
	}
	if err := point("after-backup"); err != nil {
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
			return rollbackReplace(installed, tx, txPath, replaceErr, beforeRestore, restartService, replaceFile, point)
		case hashErr == nil && digest == oldHash:
			return abortFreshTransaction(replaceErr, txPath, installed, restartService)
		default:
			if hashErr != nil {
				return errors.Join(ErrRecoveryPending, replaceErr, fmt.Errorf("verify installed agent after failed replace: %w", hashErr))
			}
			return errors.Join(ErrRecoveryPending, replaceErr, errors.New("installed agent checksum changed unexpectedly"))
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

func recoverLegacyBackupWithService(
	installed, txPath string,
	replaceFile func(string, string) error,
	stop, restart func() error,
) error {
	backup := replaceBackupPath(installed)
	info, err := os.Lstat(backup)
	if err != nil || !info.Mode().IsRegular() {
		return nil
	}
	digest, err := fileSHA256(backup)
	if err != nil {
		return errors.Join(ErrRecoveryPending, fmt.Errorf("read previous agent backup: %w", err))
	}
	tx := replaceTransaction{
		Version:        1,
		State:          replaceStatePrepared,
		PreviousSHA256: digest,
		TargetSHA256:   digest,
	}
	if err := writeReplaceTransaction(txPath, tx); err != nil {
		return errors.Join(ErrRecoveryPending, fmt.Errorf("record legacy recovery transaction: %w", err))
	}
	return recoverTransactionFilesAndService(
		installed,
		txPath,
		tx,
		replaceFile,
		serviceOperations{stop: stop, restart: restart},
	)
}

func failFreshInstalled(
	cause error,
	beforeReplace func() error,
	restart func() error,
) error {
	if beforeReplace != nil {
		if err := beforeReplace(); err != nil {
			cause = errors.Join(cause, fmt.Errorf("stop installed agent: %w", err))
			return cause
		}
	}
	if err := restart(); err != nil {
		return errors.Join(cause, fmt.Errorf("restart installed agent: %w", err))
	}
	return cause
}

func abortFreshTransaction(cause error, txPath, installed string, restart func() error) error {
	if restartErr := restart(); restartErr != nil {
		return errors.Join(cause, ErrRecoveryPending, fmt.Errorf("restart installed agent: %w", restartErr))
	}
	if err := removeReplaceTransaction(txPath); err != nil {
		return errors.Join(cause, ErrRecoveryPending, fmt.Errorf("clean update transaction: %w", err))
	}
	cleanupReplaceTemps(installed)
	return cause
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
		errs = append(errs, ErrRecoveryPending, fmt.Errorf("restore previous agent file: %w", err))
		return joinErrors(errs)
	}
	if err := point("after-restore-file"); err != nil {
		errs = append(errs, err)
		return joinErrors(errs)
	}
	if err := restart(); err != nil {
		errs = append(errs, ErrRecoveryPending, fmt.Errorf("restart previous agent service: %w", err))
		return joinErrors(errs)
	}
	if err := removeReplaceTransaction(txPath); err != nil {
		errs = append(errs, ErrRecoveryPending, fmt.Errorf("complete rollback transaction: %w", err))
		return joinErrors(errs)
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
