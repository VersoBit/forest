package transport

import (
	"context"
	"sync"
	"testing"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
)

type blockingPoster struct {
	mu          sync.Mutex
	calls       int
	started     chan struct{}
	release     chan struct{}
	firstErr    error
	posted      []commands.Event
	postedBatch [][]commands.Event
}

func (p *blockingPoster) PostEvents(_ context.Context, _ string, evs []commands.Event) error {
	p.mu.Lock()
	call := p.calls
	p.calls++
	p.mu.Unlock()
	if call == 0 {
		close(p.started)
		<-p.release
		if p.firstErr != nil {
			return p.firstErr
		}
	}
	p.mu.Lock()
	p.posted = append(p.posted, evs...)
	p.postedBatch = append(p.postedBatch, append([]commands.Event(nil), evs...))
	p.mu.Unlock()
	return nil
}

func (p *blockingPoster) postedSeqs() map[int64]bool {
	p.mu.Lock()
	defer p.mu.Unlock()
	out := map[int64]bool{}
	for _, ev := range p.posted {
		out[ev.Seq] = true
	}
	return out
}

func outboxQueueLen(o *Outbox) int {
	o.mu.Lock()
	defer o.mu.Unlock()
	n := 0
	for _, q := range o.queues {
		n += len(q)
	}
	return n
}

func TestOutboxOverflowDuringInFlightPostKeepsQueuesAndPendingConsistent(t *testing.T) {
	for _, tc := range []struct {
		name     string
		firstErr error
	}{
		{"success", nil},
		{"retryable error", &StatusError{Code: 503}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			poster := &blockingPoster{started: make(chan struct{}), release: make(chan struct{}), firstErr: tc.firstErr}
			ob := NewOutbox(poster, nil)
			ob.MaxPending = 4
			ob.MaxBatch = 100

			for _, ev := range []commands.Event{
				{CommandID: "c", Seq: 0, Kind: commands.KindStarted},
				{CommandID: "c", Seq: 1, Kind: commands.KindOutput, Data: "in-flight"},
				{CommandID: "c", Seq: 2, Kind: commands.KindProgress},
				{CommandID: "c", Seq: 3, Kind: commands.KindFinished},
			} {
				ob.Emit(ev)
			}

			flushDone := make(chan error, 1)
			go func() { flushDone <- ob.Flush(context.Background()) }()
			select {
			case <-poster.started:
			case <-time.After(2 * time.Second):
				t.Fatal("Flush never reached the poster")
			}

			for i := 0; i < 10; i++ {
				ob.Emit(commands.Event{CommandID: "c", Seq: int64(4 + i), Kind: commands.KindOutput})
				if p := ob.Pending(); p < 0 || p != outboxQueueLen(ob) {
					t.Fatalf("after overflow emit %d: pending=%d queue=%d", i, p, outboxQueueLen(ob))
				}
			}
			ob.Emit(commands.Event{CommandID: "c", Seq: 14, Kind: commands.KindProgress})
			ob.Emit(commands.Event{CommandID: "c", Seq: 15, Kind: commands.KindFinished})
			if p := ob.Pending(); p < 0 || p != outboxQueueLen(ob) {
				t.Fatalf("before release: pending=%d queue=%d", p, outboxQueueLen(ob))
			}

			close(poster.release)
			select {
			case err := <-flushDone:
				if tc.firstErr == nil && err != nil {
					t.Fatalf("Flush: %v", err)
				}
				if tc.firstErr != nil && err == nil {
					t.Fatal("Flush succeeded, want retryable error")
				}
			case <-time.After(2 * time.Second):
				t.Fatal("Flush did not finish")
			}

			if p := ob.Pending(); p < 0 || p != outboxQueueLen(ob) {
				t.Fatalf("after Flush: pending=%d queue=%d", p, outboxQueueLen(ob))
			}

			if tc.firstErr != nil {
				// Nothing from the in-flight batch may have been dropped by the overflow while the post was
				// failing: the retry must carry the exact same prefix again.
				ob.mu.Lock()
				kept := map[int64]bool{}
				for _, ev := range ob.queues["c"] {
					kept[ev.Seq] = true
				}
				ob.mu.Unlock()
				for _, seq := range []int64{0, 1, 2, 3, 14, 15} {
					if !kept[seq] {
						t.Fatalf("event seq %d was dropped while its post was in flight; queued=%v", seq, kept)
					}
				}
				if err := ob.Flush(context.Background()); err != nil {
					t.Fatalf("retry Flush: %v", err)
				}
				if p := ob.Pending(); p != 0 {
					t.Fatalf("pending after retry = %d, want 0", p)
				}
			} else if p := ob.Pending(); p != 0 {
				t.Fatalf("pending after success = %d, want 0", p)
			}

			got := poster.postedSeqs()
			for _, seq := range []int64{0, 1, 2, 3, 14, 15} {
				if !got[seq] {
					t.Fatalf("event seq %d was never posted; posted=%v", seq, got)
				}
			}
		})
	}
}
