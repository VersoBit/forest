package supervisor

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"

	"github.com/VersoBit/forest/agent/internal/cgroup"
)

func TestAcquireHandoffRejectsSupervisedProgramsAndWaiting(t *testing.T) {
	s, _, _ := newSup(t)
	autostart := false
	ctx := context.Background()
	if _, err := s.Apply(ctx, []Program{
		{Name: "zeta", Command: sh("true"), Autostart: &autostart},
		{Name: "alpha", Command: sh("true"), Autostart: &autostart},
	}); err != nil {
		t.Fatal(err)
	}
	release, err := s.AcquireHandoff()
	want := "agent handoff unsafe: supervised programs present (alpha, zeta); no process ownership transfer is available"
	if err == nil || release != nil || err.Error() != want {
		t.Fatalf("release nil=%v err=%v, want %q", release == nil, err, want)
	}
	// A restored program waiting for its secrets still owns process slots (and log files): it counts too.
	s.mu.Lock()
	s.waiting = map[string]waitingProgram{"secret-worker": {spec: Program{Name: "secret-worker"}}}
	s.mu.Unlock()
	_, err = s.AcquireHandoff()
	want = "agent handoff unsafe: supervised programs present (alpha, secret-worker, zeta); no process ownership transfer is available"
	if err == nil || err.Error() != want {
		t.Fatalf("err=%v, want %q", err, want)
	}
}

func TestAcquireHandoffRejectsProgramsWaitingAfterStart(t *testing.T) {
	dir := t.TempDir()
	state := filepath.Join(dir, "state")
	if err := os.MkdirAll(state, 0o700); err != nil {
		t.Fatal(err)
	}
	proc := `{"programs":[{"name":"shop.worker","command":["/bin/sh","-c","exec sleep 30"]}],"secret_keys":{"shop.worker":["APP_KEY"]}}`
	if err := os.WriteFile(filepath.Join(state, "proc.json"), []byte(proc), 0o600); err != nil {
		t.Fatal(err)
	}
	s := New(Options{StateDir: state, LogDir: filepath.Join(dir, "log"), SecretsPath: filepath.Join(dir, "secrets.json")})
	t.Cleanup(s.Shutdown)
	if err := s.Start(context.Background()); err != nil {
		t.Fatal(err)
	}
	_, err := s.AcquireHandoff()
	if err == nil || !strings.Contains(err.Error(), "supervised programs present (shop.worker)") {
		t.Fatalf("waiting program not refused: %v", err)
	}
}

func TestAcquireHandoffBlocksApplyAndRestart(t *testing.T) {
	s, _, _ := newSup(t)
	fs := &fakeSlices{}
	s.opts.Slices = fs
	ctx := context.Background()
	autostart := false
	p := Program{Name: "web", Command: sh("true"), Autostart: &autostart}
	slices := []cgroup.Slice{{Name: "site_shop", MemoryMaxBytes: 64 << 20}}

	release, err := s.AcquireHandoff()
	if err != nil || release == nil {
		t.Fatalf("acquire: %v", err)
	}
	if _, err := s.AcquireHandoff(); err == nil || !strings.Contains(err.Error(), "already pending") {
		t.Fatalf("nested reservation: %v", err)
	}
	if _, err := s.Apply(ctx, []Program{p}); err == nil || err.Error() != "agent handoff pending: proc.apply refused" {
		t.Fatalf("Apply while reserved: %v", err)
	}
	if res, err := s.ApplyWithSlices(ctx, []Program{p}, slices); err == nil || err.Error() != "agent handoff pending: proc.apply refused" || len(res.Slices) != 0 {
		t.Fatalf("ApplyWithSlices while reserved: res=%+v err=%v", res, err)
	}
	if len(fs.calls) != 0 {
		t.Fatalf("slice side effects ran while reserved: %v", fs.calls)
	}
	if err := s.Restart(ctx, nil); err == nil || err.Error() != "agent handoff pending: proc.restart refused" {
		t.Fatalf("Restart while reserved: %v", err)
	}
	release()
	release() // idempotent

	release2, err := s.AcquireHandoff()
	if err != nil {
		t.Fatalf("reacquire: %v", err)
	}
	release() // a stale release must not clear the later reservation
	if _, err := s.Apply(ctx, []Program{p}); err == nil || err.Error() != "agent handoff pending: proc.apply refused" {
		t.Fatalf("stale release cleared the reservation: %v", err)
	}
	if _, err := s.AcquireHandoff(); err == nil || !strings.Contains(err.Error(), "already pending") {
		t.Fatalf("nested reservation after reacquire: %v", err)
	}
	release2()
	release2()

	res, err := s.ApplyWithSlices(ctx, []Program{p}, slices)
	if err != nil || len(res.Started) != 1 || len(fs.calls) == 0 {
		t.Fatalf("after release: res=%+v err=%v slices=%v", res, err, fs.calls)
	}
	if err := s.Restart(ctx, []string{"web"}); err != nil {
		t.Fatalf("Restart after release: %v", err)
	}
}

func TestAcquireHandoffSerializesWithApply(t *testing.T) {
	s, _, _ := newSup(t)
	ctx := context.Background()
	autostart := false
	p := Program{Name: "web", Command: sh("true"), Autostart: &autostart}
	for i := 0; i < 25; i++ {
		var wg sync.WaitGroup
		var applyRes ApplyResult
		var applyErr, handErr error
		var release func()
		start := make(chan struct{})
		wg.Add(2)
		go func() {
			defer wg.Done()
			<-start
			applyRes, applyErr = s.Apply(ctx, []Program{p})
		}()
		go func() {
			defer wg.Done()
			<-start
			release, handErr = s.AcquireHandoff()
		}()
		close(start)
		wg.Wait()
		if handErr == nil {
			if applyErr == nil || !strings.Contains(applyErr.Error(), "agent handoff pending: proc.apply refused") {
				t.Fatalf("reservation won but Apply: %v %+v", applyErr, applyRes)
			}
			if len(applyRes.Started) != 0 || len(s.Status(nil)) != 0 {
				t.Fatalf("Apply changed state while reserved: %+v", applyRes)
			}
			if err := s.Restart(ctx, nil); err == nil || err.Error() != "agent handoff pending: proc.restart refused" {
				t.Fatalf("Restart while reserved: %v", err)
			}
			release()
			continue
		}
		if applyErr != nil || len(applyRes.Started) != 1 {
			t.Fatalf("Apply won but err=%v res=%+v handErr=%v", applyErr, applyRes, handErr)
		}
		if !strings.Contains(handErr.Error(), "supervised programs present (web)") {
			t.Fatalf("handoff after Apply: %v", handErr)
		}
		if _, err := s.Apply(ctx, nil); err != nil {
			t.Fatal(err)
		}
	}

	release, err := s.AcquireHandoff()
	if err != nil {
		t.Fatalf("acquire for concurrent release: %v", err)
	}
	var wg sync.WaitGroup
	for i := 0; i < 8; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			release()
		}()
	}
	wg.Wait()
	release2, err := s.AcquireHandoff()
	if err != nil {
		t.Fatalf("acquire after concurrent release: %v", err)
	}
	release() // stale, after a later reservation
	if _, err := s.Apply(ctx, []Program{p}); err == nil || !strings.Contains(err.Error(), "proc.apply refused") {
		t.Fatalf("stale release unlocked a later reservation: %v", err)
	}
	release2()
}
