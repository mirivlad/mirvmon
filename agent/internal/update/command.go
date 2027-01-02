package update

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os/exec"
	"path/filepath"
	"time"
)

const (
	commandWaitDelay = 250 * time.Millisecond
	commandOutputMax = 64 * 1024
)

type limitedBuffer struct {
	buffer bytes.Buffer
	limit  int
}

func (target *limitedBuffer) Write(data []byte) (int, error) {
	if target.limit <= 0 {
		return len(data), nil
	}
	remaining := target.limit - target.buffer.Len()
	if remaining > 0 {
		if len(data) > remaining {
			_, _ = target.buffer.Write(data[:remaining])
		} else {
			_, _ = target.buffer.Write(data)
		}
	}
	return len(data), nil
}

func runBoundedCommand(timeout time.Duration, outputLimit int, cleanupDescendants bool, name string, arguments ...string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	command := exec.CommandContext(ctx, name, arguments...)
	command.WaitDelay = commandWaitDelay
	handle := prepareBoundedCommand(command, cleanupDescendants)
	stdout := limitedBuffer{limit: outputLimit}
	command.Stdout = &stdout
	err := startBoundedCommand(command, handle)
	if err == nil {
		err = command.Wait()
	}
	finishBoundedCommand(handle)
	if err != nil {
		if errors.Is(ctx.Err(), context.DeadlineExceeded) {
			return stdout.buffer.Bytes(), fmt.Errorf("%s timed out after %s: %w", filepath.Base(name), timeout, ctx.Err())
		}
		return stdout.buffer.Bytes(), err
	}
	return stdout.buffer.Bytes(), nil
}
