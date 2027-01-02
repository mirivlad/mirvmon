package update

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"

	"github.com/mirivlad/mirvmon/agent/internal/atomicfile"
)

const (
	replaceStatePrepared  = "prepared"
	replaceStateCommitted = "committed"
)

// replaceTransaction is the durable journal for replacing the installed
// executable. It contains only digests of the old and new binaries.
type replaceTransaction struct {
	Version        int    `json:"version"`
	State          string `json:"state"`
	PreviousSHA256 string `json:"previous_sha256"`
	TargetSHA256   string `json:"target_sha256"`
}

func replacementPath(installed, suffix string) string {
	return installed + suffix
}

func replaceTransactionPath(installed string) string {
	return replacementPath(installed, ".update-transaction")
}

func replaceBackupPath(installed string) string {
	return replacementPath(installed, ".previous")
}

func (tx replaceTransaction) validate() error {
	if tx.Version != 1 ||
		(tx.State != replaceStatePrepared && tx.State != replaceStateCommitted) ||
		!checksumPattern.MatchString(tx.PreviousSHA256) ||
		!checksumPattern.MatchString(tx.TargetSHA256) {
		return errors.New("invalid update transaction")
	}
	return nil
}

func readReplaceTransaction(path string) (replaceTransaction, bool, error) {
	file, err := os.Open(path)
	if os.IsNotExist(err) {
		return replaceTransaction{}, false, nil
	}
	if err != nil {
		return replaceTransaction{}, false, err
	}
	defer file.Close()
	contents, err := io.ReadAll(io.LimitReader(file, 4097))
	if err != nil {
		return replaceTransaction{}, false, err
	}
	if len(contents) > 4096 {
		return replaceTransaction{}, false, errors.New("update transaction is too large")
	}
	var tx replaceTransaction
	if err := json.Unmarshal(contents, &tx); err != nil {
		return replaceTransaction{}, false, fmt.Errorf("decode update transaction: %w", err)
	}
	if err := tx.validate(); err != nil {
		return replaceTransaction{}, false, err
	}
	return tx, true, nil
}

func writeReplaceTransaction(path string, tx replaceTransaction) error {
	if err := tx.validate(); err != nil {
		return err
	}
	contents, err := json.Marshal(tx)
	if err != nil {
		return err
	}
	return atomicfile.Write(path, contents, 0600)
}

func removeReplaceTransaction(path string) error {
	if err := os.Remove(path); err != nil && !os.IsNotExist(err) {
		return err
	}
	return platformSyncDirectory(filepath.Dir(path))
}

func fileSHA256(path string) (string, error) {
	file, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer file.Close()
	digest := sha256.New()
	if _, err := io.Copy(digest, file); err != nil {
		return "", err
	}
	return hex.EncodeToString(digest.Sum(nil)), nil
}

func verifyDigest(path, expected string) error {
	digest, err := fileSHA256(path)
	if err != nil {
		return err
	}
	if digest != expected {
		return errors.New("checksum mismatch")
	}
	return nil
}
