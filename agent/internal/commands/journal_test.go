package commands

import (
	"context"
	"errors"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"testing"
)

func newJournalDispatcher(path string) *Dispatcher {
	d := NewDispatcher(context.Background(), NewRegistry(), &Collector{}, slog.New(slog.NewTextHandler(io.Discard, nil)))
	d.journalPath = path
	return d
}

func TestWriteJournalFailureKeepsPreviousJournalAndSequence(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "commands.json")
	d := newJournalDispatcher(path)

	first := []byte(`{"version":1,"entries":[{"command_id":"A"}]}`)
	d.writeJournal(1, first)
	if d.journalWritten != 1 {
		t.Fatalf("journalWritten = %d, want 1", d.journalWritten)
	}
	if b, err := os.ReadFile(path); err != nil || string(b) != string(first) {
		t.Fatalf("initial journal = %q, err %v", b, err)
	}

	origWrite, origSync := journalWrite, journalSync
	t.Cleanup(func() { journalWrite, journalSync = origWrite, origSync })

	failures := []struct {
		name   string
		inject func()
		seq    uint64
	}{
		{"write", func() {
			journalWrite = func(*os.File, []byte) error { return errors.New("injected write failure") }
		}, 2},
		{"sync", func() {
			journalWrite = origWrite
			journalSync = func(*os.File) error { return errors.New("injected sync failure") }
		}, 3},
	}
	for _, tc := range failures {
		t.Run(tc.name, func(t *testing.T) {
			journalWrite, journalSync = origWrite, origSync
			tc.inject()
			d.writeJournal(tc.seq, []byte(`{"version":1,"entries":[{"command_id":"CORRUPT"}]}`))
			if d.journalWritten != 1 {
				t.Fatalf("journalWritten advanced to %d after %s failure, want 1", d.journalWritten, tc.name)
			}
			if b, err := os.ReadFile(path); err != nil || string(b) != string(first) {
				t.Fatalf("journal changed after %s failure: %q, err %v", tc.name, b, err)
			}
			entries, err := os.ReadDir(dir)
			if err != nil {
				t.Fatal(err)
			}
			for _, e := range entries {
				if filepath.Base(e.Name()) != "commands.json" {
					t.Fatalf("temporary file left behind after %s failure: %s", tc.name, e.Name())
				}
			}
		})
	}

	journalWrite, journalSync = origWrite, origSync
	second := []byte(`{"version":1,"entries":[{"command_id":"B"}]}`)
	d.writeJournal(4, second)
	if d.journalWritten != 4 {
		t.Fatalf("journalWritten = %d after retry, want 4", d.journalWritten)
	}
	if b, err := os.ReadFile(path); err != nil || string(b) != string(second) {
		t.Fatalf("retried journal = %q, err %v", b, err)
	}
}

func TestWriteJournalRenameFailureDoesNotAdvanceSequence(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "not-a-file")
	if err := os.Mkdir(path, 0o700); err != nil {
		t.Fatal(err)
	}
	d := newJournalDispatcher(path)
	d.writeJournal(1, []byte(`{"version":1}`))
	if d.journalWritten != 0 {
		t.Fatalf("journalWritten advanced to %d after rename failure", d.journalWritten)
	}
}
