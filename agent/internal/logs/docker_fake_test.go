package logs

import (
	"context"
	"encoding/json"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"testing"
	"time"
)

// fakeDockerFollower starts a fake Docker Engine on a unix socket serving one container (meta) whose /logs handler is
// logs, configures the follower with labels, syncs it and waits until want records reach the sink.
func fakeDockerFollower(t *testing.T, meta map[string]any, labels map[string]string, onList func(*http.Request), logs func(http.ResponseWriter, *http.Request), want int) *memSink {
	t.Helper()
	id, _ := meta["Id"].(string)
	dir, err := os.MkdirTemp("", "fd-")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(dir) })
	sock := filepath.Join(dir, "d.sock")
	l, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	mux := http.NewServeMux()
	mux.HandleFunc("/containers/json", func(w http.ResponseWriter, r *http.Request) {
		if onList != nil {
			onList(r)
		}
		json.NewEncoder(w).Encode([]map[string]any{meta})
	})
	mux.HandleFunc("/containers/"+id+"/json", func(w http.ResponseWriter, r *http.Request) {
		w.Write([]byte(`{"Config":{"Tty":false}}`))
	})
	mux.HandleFunc("/containers/"+id+"/logs", logs)
	srv := &http.Server{Handler: mux}
	go srv.Serve(l)
	t.Cleanup(func() { srv.Close() })
	sink := &memSink{}
	d := NewDocker(sock, sink, nil)
	d.Configure(true, labels)
	ctx, cancel := context.WithCancel(context.Background())
	t.Cleanup(cancel)
	d.Sync(ctx)
	deadline := time.Now().Add(3 * time.Second)
	for len(sink.bodies()) < want && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	return sink
}
