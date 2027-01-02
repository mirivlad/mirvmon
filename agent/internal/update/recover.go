package update

import (
	"errors"
	"fmt"
	"os"
)

// ErrRecoveryPending reports that an interrupted update still has a durable
// journal and must be recovered before any new update proceeds.
var ErrRecoveryPending = errors.New("update recovery pending")

type serviceOperations struct {
	stop    func() error
	restart func() error
	ensure  func() error
}

var platformService = platformServiceOperations()

// RecoverInterrupted restores the previous agent from a durable transaction
// journal without requiring a network, server authorization, request, or
// staged candidate. The journal is removed only after the restored file and
// the restarted service have been verified.
func RecoverInterrupted(installedPath string) error {
	unlock, err := acquireUpdateLock(installedPath)
	if err != nil {
		return errors.Join(ErrRecoveryPending, err)
	}
	defer unlock()
	return recoverInterruptedLocked(installedPath)
}

func recoverInterruptedLocked(installedPath string) error {
	txPath := replaceTransactionPath(installedPath)
	tx, exists, err := readReplaceTransaction(txPath)
	if err != nil {
		return errors.Join(ErrRecoveryPending, fmt.Errorf("read update transaction: %w", err))
	}
	if exists {
		return recoverTransactionFilesAndService(
			installedPath,
			txPath,
			tx,
			platformReplaceFile,
			platformService,
		)
	}
	return recoverLegacyMissingInstalled(installedPath)
}

// RecoverInterruptedAndEnsureService is used by the Windows watchdog and SCM
// recovery command: it recovers a pending journal and also restarts an
// unchanged installed agent if a crash happened after stopping the service.
func RecoverInterruptedAndEnsureService(installedPath string) error {
	unlock, err := acquireUpdateLock(installedPath)
	if err != nil {
		return errors.Join(ErrRecoveryPending, err)
	}
	defer unlock()
	if err := recoverInterruptedLocked(installedPath); err != nil {
		return err
	}
	if platformService.ensure == nil {
		return nil
	}
	if err := platformService.ensure(); err != nil {
		return errors.Join(ErrRecoveryPending, fmt.Errorf("ensure previous agent service: %w", err))
	}
	return nil
}

func recoverLegacyMissingInstalled(installedPath string) error {
	if _, err := os.Stat(installedPath); err == nil {
		return nil
	} else if !os.IsNotExist(err) {
		return errors.Join(ErrRecoveryPending, fmt.Errorf("inspect installed agent: %w", err))
	}
	backup := replaceBackupPath(installedPath)
	info, err := os.Lstat(backup)
	if err != nil || !info.Mode().IsRegular() {
		return nil
	}
	digest, err := fileSHA256(backup)
	if err != nil {
		return errors.Join(ErrRecoveryPending, fmt.Errorf("read previous agent backup: %w", err))
	}
	txPath := replaceTransactionPath(installedPath)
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
		installedPath,
		txPath,
		tx,
		platformReplaceFile,
		platformService,
	)
}

func recoverTransactionFilesAndService(
	installedPath, txPath string,
	tx replaceTransaction,
	replaceFile func(string, string) error,
	ops serviceOperations,
) error {
	if tx.State == replaceStateCommitted && verifyDigest(installedPath, tx.TargetSHA256) == nil {
		if ops.ensure != nil {
			if err := ops.ensure(); err != nil {
				return errors.Join(ErrRecoveryPending, fmt.Errorf("ensure committed agent service: %w", err))
			}
		}
		if err := removeReplaceTransaction(txPath); err != nil {
			return errors.Join(ErrRecoveryPending, fmt.Errorf("clean committed update transaction: %w", err))
		}
		cleanupReplaceTemps(installedPath)
		return nil
	}

	var stopErr error
	if ops.stop != nil {
		stopErr = ops.stop()
	}
	fileErr := error(nil)
	if verifyDigest(installedPath, tx.PreviousSHA256) != nil {
		if err := restoreExecutableFromBackup(installedPath, replaceBackupPath(installedPath), tx.PreviousSHA256, replaceFile); err != nil {
			fileErr = fmt.Errorf("restore previous agent file: %w", err)
		}
	}
	if fileErr != nil {
		errs := []error{ErrRecoveryPending, fileErr}
		if stopErr != nil {
			errs = append(errs, fmt.Errorf("stop installed agent for recovery: %w", stopErr))
		}
		return errors.Join(errs...)
	}
	if ops.restart == nil {
		return errors.Join(ErrRecoveryPending, errors.New("restart previous agent service: service manager unavailable"))
	}
	if err := ops.restart(); err != nil {
		errs := []error{ErrRecoveryPending, fmt.Errorf("restart previous agent service: %w", err)}
		if stopErr != nil {
			errs = append(errs, fmt.Errorf("stop installed agent for recovery: %w", stopErr))
		}
		return errors.Join(errs...)
	}
	if err := removeReplaceTransaction(txPath); err != nil {
		return errors.Join(ErrRecoveryPending, fmt.Errorf("complete update recovery: %w", err))
	}
	cleanupReplaceTemps(installedPath)
	return nil
}
