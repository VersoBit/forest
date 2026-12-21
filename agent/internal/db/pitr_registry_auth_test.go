package db

import (
	"context"
	"errors"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/docker"
)

// A point-in-time restore pulls its copy's image pinned by digest, with the scoped registry credential when the major
// is overridden, and without one for the default registry (no credential is ever sent implicitly).
func TestPITRRestorePullsWithRegistryAuth(t *testing.T) {
	for _, c := range []struct {
		name string
		auth *docker.Auth
	}{
		{"overridden registry", &docker.Auth{Server: "registry.example.com", Username: "forest-scoped", Password: "scoped-token"}},
		{"default registry", nil},
	} {
		t.Run(c.name, func(t *testing.T) {
			h := newHarness(t)
			store := newObjectStore(t)
			h.db.d.HTTP = store.srv.Client()
			h.db.d.FreeBytes = func(string) (int64, error) { return 100 << 30, nil }
			p := restorePayload(t, store, "postgres")
			p.RegistryAuth = c.auth
			// The pull is the first thing the restore does: fail it and look at what it was given.
			h.dock.pullErr = errors.New("denied by the registry")

			if _, err := h.db.PITRRestore(context.Background(), p, stream()); err == nil {
				t.Fatal("the pull failure was hidden")
			}

			ref := p.Instance.ref()
			got := h.dock.auths[ref]
			if c.auth == nil {
				if got != nil {
					t.Errorf("pulled with %+v", got)
				}
			} else if got == nil || got.Server != c.auth.Server || got.Username != c.auth.Username || got.Password != c.auth.Password {
				t.Errorf("pull auth %+v", got)
			}
			if !strings.Contains(ref, "@sha256:") {
				t.Errorf("not pulled pinned by digest: %s", ref)
			}
		})
	}
}

func TestPITRRestoreSecretsIncludeRegistryAuth(t *testing.T) {
	p := PITRRestorePayload{Password: "pw", Inspection: UserSpec{Password: "inspect"}, RegistryAuth: &docker.Auth{Password: "scoped-token"}}

	found := false
	for _, s := range p.Secrets() {
		if s == "scoped-token" {
			found = true
		}
	}
	if !found {
		t.Errorf("secrets %v", p.Secrets())
	}
}
