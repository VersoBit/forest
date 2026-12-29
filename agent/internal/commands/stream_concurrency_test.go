package commands

import (
	"sync"
	"testing"
	"time"
)

// gatedSink blocks the first output event before recording it, without blocking other Emit calls, so a test can
// hold an in-flight flush while another emitter races it.
type gatedSink struct {
	mu      sync.Mutex
	events  []Event
	blocked bool
	entered chan struct{}
	release chan struct{}
}

func (g *gatedSink) Emit(ev Event) {
	if ev.Kind == KindOutput {
		g.mu.Lock()
		block := !g.blocked
		if block {
			g.blocked = true
		}
		g.mu.Unlock()
		if block {
			close(g.entered)
			<-g.release
		}
	}
	g.mu.Lock()
	g.events = append(g.events, ev)
	g.mu.Unlock()
}

func (g *gatedSink) snapshot() []Event {
	g.mu.Lock()
	defer g.mu.Unlock()
	return append([]Event(nil), g.events...)
}

func TestFlushWaitsForInFlightFlushAndPreservesEventOrder(t *testing.T) {
	for name, emitTerminal := range map[string]func(*stream){
		"progress": func(s *stream) { s.Progress(0.5) },
		"finished": func(s *stream) {
			s.flush()
			s.emit(Event{Kind: KindFinished})
		},
	} {
		t.Run(name, func(t *testing.T) {
			sink := &gatedSink{entered: make(chan struct{}), release: make(chan struct{})}
			s := newStream("cmd", sink, time.Now)
			if _, err := s.Stdout().Write([]byte("first")); err != nil {
				t.Fatal(err)
			}
			flushDone := make(chan struct{})
			go func() {
				s.timedFlush()
				close(flushDone)
			}()
			select {
			case <-sink.entered:
			case <-time.After(2 * time.Second):
				t.Fatal("first flush never reached the sink")
			}

			if _, err := s.Stdout().Write([]byte("second")); err != nil {
				t.Fatal(err)
			}
			emitDone := make(chan struct{})
			go func() {
				emitTerminal(s)
				close(emitDone)
			}()

			// A correct stream makes the terminal emitter wait for the in-flight flush. Without that, it
			// completes while the flush is still blocked and its event reaches the sink first.
			select {
			case <-emitDone:
			case <-time.After(150 * time.Millisecond):
			}
			close(sink.release)
			select {
			case <-flushDone:
			case <-time.After(2 * time.Second):
				t.Fatal("first flush did not finish")
			}
			select {
			case <-emitDone:
			case <-time.After(2 * time.Second):
				t.Fatal("terminal emitter did not finish")
			}

			evs := sink.snapshot()
			if len(evs) != 3 {
				t.Fatalf("events = %+v, want 3", evs)
			}
			lastOutput, terminal := -1, -1
			var data string
			for i, ev := range evs {
				if ev.Seq != int64(i) {
					t.Fatalf("delivery order seq mismatch at %d: %+v", i, evs)
				}
				if ev.Kind == KindOutput {
					lastOutput = i
					data += ev.Data
				}
				if ev.Kind == KindProgress || ev.Kind == KindFinished {
					terminal = i
				}
			}
			if data != "firstsecond" {
				t.Fatalf("output = %q, want concatenated in order", data)
			}
			if lastOutput < 0 || terminal < 0 || lastOutput > terminal {
				t.Fatalf("output delivered after terminal event: %+v", evs)
			}
		})
	}
}
