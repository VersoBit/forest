package sandbox

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"

	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

// ctxCheckRunner records any command invoked with a cancelled context.
type ctxCheckRunner struct {
	*runnertest.Fake
	mu        sync.Mutex
	cancelled []string
}

func (r *ctxCheckRunner) Run(ctx context.Context, c runner.Cmd) (runner.Result, error) {
	if ctx.Err() != nil {
		r.mu.Lock()
		r.cancelled = append(r.cancelled, c.String())
		r.mu.Unlock()
		return runner.Result{ExitCode: -1}, ctx.Err()
	}
	return r.Fake.Run(ctx, c)
}

func (r *ctxCheckRunner) cancelledCalls() []string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return append([]string(nil), r.cancelled...)
}

func TestCreateFailureTearsDownWithLiveContext(t *testing.T) {
	e := newEnv(t)
	e.runscList(map[string]string{})
	w := &ctxCheckRunner{Fake: e.run}
	e.svc.d.Runner = w
	ctx, cancel := context.WithCancel(context.Background())
	e.run.OnFunc("sh -c", func(runnertest.Call) (runner.Result, error) {
		cancel()
		return runner.Result{ExitCode: 1}, nil
	})

	if _, err := e.svc.Create(ctx, createPayload(NetInternet), nil); err == nil || !strings.Contains(err.Error(), "runsc run") {
		t.Fatalf("Create error = %v, want runsc run failure", err)
	}
	if got := w.cancelledCalls(); len(got) != 0 {
		t.Fatalf("teardown ran commands with cancelled context: %v", got)
	}
	if _, err := os.Stat(e.svc.dir(sid)); !os.IsNotExist(err) {
		t.Fatalf("state directory left behind: %v", err)
	}
	if ip, err := e.svc.alloc.Allocate("other"); err != nil || ip != "10.88.0.2" {
		t.Fatalf("address not released after failed create: %q, %v", ip, err)
	}
}

func TestSnapshotStopTearsDownWithLiveContext(t *testing.T) {
	e := newEnv(t)
	e.running(t)
	w := &ctxCheckRunner{Fake: e.run}
	e.svc.d.Runner = w
	ctx, cancel := context.WithCancel(context.Background())
	e.run.OnFunc("runsc --root="+e.svc.d.RunscRoot+" checkpoint", func(c runnertest.Call) (runner.Result, error) {
		for _, a := range c.Args {
			if p, ok := strings.CutPrefix(a, "--image-path="); ok {
				_ = os.WriteFile(filepath.Join(p, "pages.img"), make([]byte, 100), 0o600)
			}
		}
		cancel()
		return runner.Result{}, nil
	})
	leave := false
	if _, err := e.svc.Snapshot(ctx, SnapshotPayload{ID: sid, SnapshotID: snap, LeaveRunning: &leave}, nil); err != nil {
		t.Fatal(err)
	}
	if got := w.cancelledCalls(); len(got) != 0 {
		t.Fatalf("teardown ran commands with cancelled context: %v", got)
	}
	if _, err := os.Stat(e.svc.dir(sid)); !os.IsNotExist(err) {
		t.Fatalf("state directory left behind: %v", err)
	}
	if ip, err := e.svc.alloc.Allocate("other"); err != nil || ip != "10.88.0.2" {
		t.Fatalf("address not released after snapshot stop: %q, %v", ip, err)
	}
}
