package builder

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func TestServePollsAndPostsEvents(t *testing.T) {
	var mu sync.Mutex
	var events bytes.Buffer
	polls, heartbeats := 0, 0
	runs := map[string]bool{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer bt_123" {
			http.Error(w, "unauthorized", 401)
			return
		}
		mu.Lock()
		defer mu.Unlock()
		switch r.URL.Path {
		case PathNextBuild:
			polls++
			if r.URL.Query().Get("builder") != "b1" || r.URL.Query().Get("wait") != "0" {
				http.Error(w, "bad query", 400)
				return
			}
			runs[r.URL.Query().Get("run")] = true
			if polls == 1 {
				w.WriteHeader(http.StatusNoContent)
				return
			}
			json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{"id": "b-srv", "mode": "native", "repo": map[string]any{"url": "https://x/y.git"}}})
		case EventsPath("b-srv"):
			if r.Header.Get("Content-Type") != "application/x-ndjson" {
				http.Error(w, "ct", 415)
				return
			}
			b, _ := io.ReadAll(r.Body)
			events.Write(b)
		case HeartbeatPath("b-srv"):
			heartbeats++
			w.WriteHeader(http.StatusNoContent)
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()
	f := &runnertest.Fake{}
	fakeGit(t, f, filepath.Join(fixtures, "static"))
	s := &Server{URL: srv.URL, Token: "bt_123", Name: "b1", Once: true, Idle: 10 * time.Millisecond, Builder: newBuilder(t, f), HTTP: srv.Client(),
		DiskSpace: func(string) (uint64, uint64, error) { return 50 << 30, 100 << 30, nil }}
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	if err := s.Run(ctx); err != nil {
		t.Fatal(err)
	}
	mu.Lock()
	defer mu.Unlock()
	evs := validateNDJSON(t, events.Bytes())
	if *evs[len(evs)-1].ExitCode != 0 || polls != 2 {
		t.Fatalf("polls=%d last=%+v", polls, evs[len(evs)-1])
	}
	// Every poll of one process carries the same run id; a heartbeat is sent as soon as the build starts.
	if len(runs) != 1 || runs[""] || heartbeats < 1 {
		t.Fatalf("runs=%v heartbeats=%d", runs, heartbeats)
	}
}

func TestServerNextAdvertisesNode26AndDecodesPolledJobs(t *testing.T) {
	// The poller decodes node_version through its Job field with tolerant JSON unmarshalling, so harmless extras
	// from a newer panel do not strand the job before it can emit started/finished events.
	polls := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != PathNextBuild {
			http.NotFound(w, r)
			return
		}
		if got := r.Header.Get(HeaderBuilderFeatures); !strings.Contains(got, BuilderFeatureNode26) {
			http.Error(w, "missing Node 26 capability header: "+got, http.StatusBadRequest)
			return
		}
		polls++
		switch polls {
		case 1:
			json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
				"id": "b-node26", "mode": "native", "repo": map[string]any{"url": "https://x/y.git"},
				"node_version": "26", "env": map[string]any{"FOREST_NODE_VERSION": "26"},
				"future_hint": map[string]any{"ignored": true},
			}})
		case 2:
			json.NewEncoder(w).Encode(map[string]any{"id": "b-invalid", "mode": "native"})
		default:
			w.WriteHeader(http.StatusNoContent)
		}
	}))
	defer srv.Close()

	s := &Server{URL: srv.URL, Token: "t", HTTP: srv.Client()}
	j, err := s.Next(context.Background())
	if err != nil {
		t.Fatalf("Node 26 job: %v", err)
	}
	if j.ID != "b-node26" || j.NodeVersion != "26" || j.Env["FOREST_NODE_VERSION"] != "26" {
		t.Fatalf("decoded job = %+v", j)
	}
	invalid, err := s.Next(context.Background())
	if err != nil || invalid.ID != "b-invalid" {
		t.Fatalf("invalid job should still decode for event handling: job=%+v err=%v", invalid, err)
	}
	if _, err := s.Next(context.Background()); !errors.Is(err, ErrNoJob) {
		t.Fatalf("204 = %v, want ErrNoJob", err)
	}
}

func TestServePostsEventsForInvalidPolledJob(t *testing.T) {
	var mu sync.Mutex
	var events bytes.Buffer
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case PathNextBuild:
			json.NewEncoder(w).Encode(map[string]any{"id": "b-invalid", "mode": "native", "future_hint": true})
		case EventsPath("b-invalid"):
			b, _ := io.ReadAll(r.Body)
			mu.Lock()
			events.Write(b)
			mu.Unlock()
		case HeartbeatPath("b-invalid"):
			w.WriteHeader(http.StatusNoContent)
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()
	s := &Server{URL: srv.URL, Token: "bt_123", Name: "b1", Once: true, Idle: 10 * time.Millisecond,
		Builder: newBuilder(t, &runnertest.Fake{}), HTTP: srv.Client(),
		DiskSpace: func(string) (uint64, uint64, error) { return 50 << 30, 100 << 30, nil }}
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	if err := s.Run(ctx); err != nil {
		t.Fatal(err)
	}
	mu.Lock()
	defer mu.Unlock()
	evs := validateNDJSON(t, events.Bytes())
	if len(evs) < 2 || evs[0].Kind != commands.KindStarted || evs[len(evs)-1].Kind != commands.KindFinished ||
		evs[len(evs)-1].ExitCode == nil || *evs[len(evs)-1].ExitCode == 0 {
		t.Fatalf("invalid job events = %+v", evs)
	}
}

func TestHeartbeatGoneAbortsTheBuild(t *testing.T) {
	var mu sync.Mutex
	beats := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		if r.URL.Path != HeartbeatPath("b1") || r.Method != http.MethodPost {
			http.NotFound(w, r)
			return
		}
		beats++
		if beats < 3 {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		w.WriteHeader(http.StatusGone)
	}))
	defer srv.Close()
	s := &Server{URL: srv.URL, Token: "t", HTTP: srv.Client(), HeartbeatInterval: 5 * time.Millisecond}
	s.Log = slogDiscard()
	aborted := make(chan struct{})
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	go s.heartbeat(ctx, "b1", func() { close(aborted) })
	select {
	case <-aborted:
	case <-ctx.Done():
		t.Fatal("a 410 heartbeat answer must abort the build")
	}
	if NewRunID() == NewRunID() || len(NewRunID()) < 8 {
		t.Fatal("run ids must be unique")
	}
}

func TestHTTPSinkGoneCancelsBuild(t *testing.T) {
	var posts int
	var mu sync.Mutex
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		posts++
		mu.Unlock()
		w.WriteHeader(http.StatusGone)
	}))
	defer srv.Close()
	cancelled := make(chan struct{})
	var calls int
	sink := (&HTTPSink{URL: srv.URL, Token: "t", Client: srv.Client(), Interval: 10 * time.Millisecond, OnGone: func() {
		calls++
		close(cancelled)
	}}).Start()
	sink.Emit(commandsEvent("b1", 0))
	select {
	case <-cancelled:
	case <-time.After(5 * time.Second):
		t.Fatal("OnGone was not called")
	}
	sink.Emit(commandsEvent("b1", 1))
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	if err := sink.Close(ctx); err != nil {
		t.Fatalf("close after 410 must not retry forever: %v", err)
	}
	if calls != 1 {
		t.Fatalf("OnGone calls = %d", calls)
	}
}

func slogDiscard() *slog.Logger { return slog.New(slog.NewTextHandler(io.Discard, nil)) }

func commandsEvent(id string, seq int64) commands.Event {
	return commands.Event{CommandID: id, Seq: seq, Kind: commands.KindOutput, At: time.Now(), Stream: "stdout", Data: "x\n"}
}
