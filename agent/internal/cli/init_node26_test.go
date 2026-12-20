package cli

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestInitDetectsNode26(t *testing.T) {
	dir := t.TempDir()
	if err := os.WriteFile(filepath.Join(dir, "package.json"), []byte(`{"name":"app","engines":{"node":"26"},"scripts":{"start":"node index.js"}}`), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "index.js"), []byte("console.log('ok')\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	d, err := detect(dir, detectOptions{})
	if err != nil {
		t.Fatal(err)
	}
	if len(d.Units) != 1 {
		t.Fatalf("units = %+v", d.Units)
	}
	unit := d.Units[0]
	if got := unit.fields.get("node"); got != "26" {
		t.Fatalf("node = %v, want 26", got)
	}
	if f := unit.fields.find("node"); f == nil || !strings.Contains(f.comment, "engines.node 26 in package.json") {
		t.Fatalf("node field = %+v", f)
	}
}

func TestInitNotesUnsupportedNodeNext(t *testing.T) {
	dir := t.TempDir()
	if err := os.WriteFile(filepath.Join(dir, "package.json"), []byte(`{"name":"app","engines":{"node":"27"},"scripts":{"start":"node index.js"}}`), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "index.js"), []byte("console.log('ok')\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	d, err := detect(dir, detectOptions{})
	if err != nil {
		t.Fatal(err)
	}
	unit := d.Units[0]
	if unit.fields.has("node") {
		t.Fatalf("unsupported node was written: %+v", unit.fields.find("node"))
	}
	if !strings.Contains(strings.Join(d.Notes, "\n"), "Node 27") || !strings.Contains(strings.Join(d.Notes, "\n"), "isn't offered") {
		t.Fatalf("notes = %v", d.Notes)
	}
}
