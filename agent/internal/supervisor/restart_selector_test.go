package supervisor

import (
	"context"
	"encoding/json"
	"testing"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
)

func finishedResult(t *testing.T, col *commands.Collector, id string) (any, string) {
	t.Helper()
	for _, ev := range col.Snapshot() {
		if ev.CommandID == id && ev.Kind == commands.KindFinished {
			return ev.Result, ev.Error
		}
	}
	t.Fatalf("no finished event for %s", id)
	return nil, ""
}

func TestRestartSelectorMatchingNothingDoesNotRestartAll(t *testing.T) {
	s, _, _ := newSup(t)
	reg := commands.NewRegistry()
	s.Register(reg)
	col := &commands.Collector{}
	d := commands.NewDispatcher(context.Background(), reg, col, nil)

	d.Submit(commands.Envelope{ID: "apply", Type: "proc.apply", TimeoutS: 30,
		Payload: json.RawMessage(`{"programs":[{"name":"w","command":["/bin/sh","-c","exec sleep 30"],"site":"shop","stop_timeout_s":2},{"name":"o","command":["/bin/sh","-c","exec sleep 30"],"site":"other","stop_timeout_s":2}]}`)})
	d.Wait()
	eventually(t, 3*time.Second, func() bool {
		st := s.Status(nil)
		return len(st) == 2 && st[0].PID > 0 && st[1].PID > 0
	}, "programs running")
	pidW := s.Status([]string{"w"})[0].PID
	pidO := s.Status([]string{"o"})[0].PID

	for _, tc := range []struct {
		id      string
		payload string
	}{
		{"unknown-site", `{"site":"ghost"}`},
		{"empty-intersection", `{"names":["o"],"site":"shop"}`},
	} {
		d.Submit(commands.Envelope{ID: tc.id, Type: "proc.restart", TimeoutS: 30, Payload: json.RawMessage(tc.payload)})
		d.Wait()
		res, errMsg := finishedResult(t, col, tc.id)
		if errMsg != "" {
			t.Fatalf("%s failed: %s", tc.id, errMsg)
		}
		rr, ok := res.(RestartResult)
		if !ok || rr.Restarted == nil || len(rr.Restarted) != 0 {
			t.Fatalf("%s result = %#v, want empty Restarted", tc.id, res)
		}
		if s.Status([]string{"w"})[0].PID != pidW || s.Status([]string{"o"})[0].PID != pidO {
			t.Fatalf("%s restarted programs despite empty selector match", tc.id)
		}
	}

	// The documented contract remains: no selector at all restarts every program.
	d.Submit(commands.Envelope{ID: "all", Type: "proc.restart", TimeoutS: 30, Payload: json.RawMessage(`{}`)})
	d.Wait()
	res, errMsg := finishedResult(t, col, "all")
	if errMsg != "" {
		t.Fatalf("all failed: %s", errMsg)
	}
	if rr := res.(RestartResult); len(rr.Restarted) != 2 {
		t.Fatalf("all result = %+v, want both programs", rr)
	}
	eventually(t, 3*time.Second, func() bool {
		return s.Status([]string{"w"})[0].PID != pidW && s.Status([]string{"o"})[0].PID != pidO
	}, "both programs restarted")
}
