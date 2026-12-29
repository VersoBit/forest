package nettool

import (
	"bytes"
	"context"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"
)

func recordSignalGroup(t *testing.T) func() []syscall.Signal {
	t.Helper()
	var mu sync.Mutex
	var sent []syscall.Signal
	orig := signalGroup
	signalGroup = func(pgid int, sig syscall.Signal) error {
		mu.Lock()
		sent = append(sent, sig)
		mu.Unlock()
		return syscall.Kill(-pgid, sig)
	}
	t.Cleanup(func() { signalGroup = orig })
	return func() []syscall.Signal {
		mu.Lock()
		defer mu.Unlock()
		return append([]syscall.Signal(nil), sent...)
	}
}

// The helper exits while a child keeps the PTY open. The fallback after one second must not signal the old
// process group once the leader has been reaped: with the gone guard the child survives.
func TestExecDoesNotSignalAfterLeaderExited(t *testing.T) {
	sent := recordSignalGroup(t)
	dir := t.TempDir()
	pidFile := filepath.Join(dir, "bg.pid")
	readyFile := filepath.Join(dir, "ready")
	// The inner shell ignores SIGHUP from the session leader's exit and keeps the PTY slave open; wait for its
	// trap to be installed before the leader exits.
	script := `sh -c 'trap "" HUP; touch ` + readyFile + `; exec sleep 5' & echo $! > ` + pidFile +
		`; while [ ! -e ` + readyFile + ` ]; do sleep 0.01; done; exit 0`
	var out bytes.Buffer
	start := time.Now()
	code, end, err := New(Options{Logger: quiet()}).exec(context.Background(), shHelper(script), 5*time.Second, &out)
	if err != nil || code != 0 || end != "" {
		t.Fatalf("code=%d end=%q err=%v", code, end, err)
	}
	b, err := os.ReadFile(pidFile)
	if err != nil {
		t.Fatalf("background pid: %v", err)
	}
	pid, err := strconv.Atoi(strings.TrimSpace(string(b)))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = syscall.Kill(pid, syscall.SIGKILL) })
	if time.Since(start) < time.Second {
		t.Fatalf("exec returned in %s: the PTY-holder fallback was not exercised", time.Since(start))
	}
	if got := sent(); len(got) != 0 {
		t.Fatalf("signals after leader exited: %v", got)
	}
	if err := syscall.Kill(pid, 0); err != nil {
		t.Fatalf("background child was killed after its leader exited: %v", err)
	}
}

func TestExecKillPathsSignalOnceWhileRunning(t *testing.T) {
	cases := []struct {
		name   string
		script string
		run    func(*Manager, *helper) (int, string, error)
		end    string
	}{
		{
			name:   "timeout",
			script: "sleep 30",
			run: func(m *Manager, h *helper) (int, string, error) {
				ctx, cancel := context.WithTimeout(context.Background(), 100*time.Millisecond)
				defer cancel()
				return m.exec(ctx, h, 30*time.Second, io.Discard)
			},
			end: endTimeout,
		},
		{
			name:   "cancelled",
			script: "sleep 30",
			run: func(m *Manager, h *helper) (int, string, error) {
				ctx, cancel := context.WithCancel(context.Background())
				defer cancel()
				time.AfterFunc(100*time.Millisecond, cancel)
				return m.exec(ctx, h, 30*time.Second, io.Discard)
			},
			end: endCancelled,
		},
		{
			name:   "output limit",
			script: "yes forest",
			run: func(m *Manager, h *helper) (int, string, error) {
				return m.exec(context.Background(), h, 30*time.Second, io.Discard)
			},
			end: endOutput,
		},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			sent := recordSignalGroup(t)
			m := New(Options{Logger: quiet(), MaxOutput: 1000})
			if code, end, err := tc.run(m, shHelper(tc.script)); err != nil || end != tc.end {
				t.Fatalf("code=%d end=%q err=%v, want end %q", code, end, err, tc.end)
			}
			time.Sleep(50 * time.Millisecond) // any delayed fallback kill would land here
			got := sent()
			if len(got) != 1 || got[0] != syscall.SIGKILL {
				t.Fatalf("signals = %v, want one SIGKILL while the helper was alive", got)
			}
		})
	}
}

func TestExecFastOutputLimitPreservesEndReason(t *testing.T) {
	m := New(Options{Logger: quiet(), MaxOutput: 100})
	// Writes well past MaxOutput into the PTY kernel buffer and exits immediately.
	script := "printf '%0500d' 0"
	var out bytes.Buffer
	_, end, err := m.exec(context.Background(), shHelper(script), 5*time.Second, &out)
	if err != nil {
		t.Fatalf("err = %v", err)
	}
	if end != endOutput {
		t.Fatalf("end = %q, want %q (output=%q)", end, endOutput, out.String())
	}
	if !strings.Contains(out.String(), "output truncated") {
		t.Fatalf("output missing truncation marker: %q", out.String())
	}
}
