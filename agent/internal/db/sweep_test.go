package db

import (
	"context"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/VersoBit/forest/agent/internal/docker"
)

func TestSweepDrillsRemovesOldLeftovers(t *testing.T) {
	h := newHarness(t)
	ctx := context.Background()
	// A drill container left by a crash (the fake reports it as created long ago), and an instance that must stay.
	h.dock.ContainerCreate(ctx, "forest-db-drill-old", docker.CreateBody{Labels: map[string]string{LabelDrill: "old"}})
	h.dock.ContainerCreate(ctx, Container(instID), docker.CreateBody{Labels: map[string]string{LabelInstance: instID}})

	old := time.Now().Add(-4 * time.Hour)
	for _, p := range []string{"/var/lib/forest/drills/old", "/run/forest/secrets/forest-db-drill-old", "/var/lib/forest/drills/young", "/run/forest/secrets/forest-db-" + instID} {
		os.MkdirAll(h.path(p), 0o700)
	}
	for _, p := range []string{"/var/lib/forest/drills/old", "/run/forest/secrets/forest-db-drill-old", "/run/forest/secrets/forest-db-" + instID} {
		os.Chtimes(h.path(p), old, old)
	}
	os.Chmod(h.path("/run/forest/secrets/forest-db-drill-old"), 0o555)

	if n := h.db.SweepDrills(ctx, DrillMaxAge); n != 3 {
		t.Fatalf("removed %d", n)
	}
	if _, ok := h.dock.containers["forest-db-drill-old"]; ok {
		t.Error("the drill container stayed")
	}
	if _, ok := h.dock.containers[Container(instID)]; !ok {
		t.Error("an instance was removed")
	}
	for p, want := range map[string]bool{
		"/var/lib/forest/drills/old": false, "/run/forest/secrets/forest-db-drill-old": false,
		"/var/lib/forest/drills/young": true, "/run/forest/secrets/forest-db-" + instID: true,
	} {
		if _, err := os.Stat(h.path(p)); (err == nil) != want {
			t.Errorf("%s exists=%v, want %v", filepath.Base(p), err == nil, want)
		}
	}
}
