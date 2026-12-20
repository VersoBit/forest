package edge

import (
	"context"
	"errors"
	"strings"
	"testing"
)

func multiGroupPayload() Payload {
	return Payload{Sites: []Site{
		{ID: "site", Domains: []string{"alias.example.test"}, Kind: "reverse_proxy", Upstreams: []Upstream{{Dial: "127.0.0.1:3000"}},
			TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/origin.pem"}, AccessLog: "site",
			SharedFallbackHosts: []string{"*.base.example.test"}},
		{ID: "site-1", Domains: []string{"origin.example.test"}, Kind: "reverse_proxy", Upstreams: []Upstream{{Dial: "127.0.0.1:3000"}},
			TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/origin.pem"}, AccessLog: "site",
			SharedFallbackHosts: []string{"*.tenant.example.test"}},
		{ID: "site-2", Domains: []string{"independent.example.test"}, Kind: "reverse_proxy", Upstreams: []Upstream{{Dial: "127.0.0.1:3000"}},
			TLS: &TLS{Mode: "internal"}, AccessLog: "independent"},
		{ID: "site-1-svc-admin", Domains: []string{"admin.example.test"}, Kind: "reverse_proxy", Upstreams: []Upstream{{Dial: "127.0.0.1:3000"}},
			TLS: &TLS{Mode: "internal"}, AccessLog: "site"},
		{ID: "site-extra", Domains: []string{"extra.example.test"}, Kind: "reverse_proxy", Upstreams: []Upstream{{Dial: "127.0.0.1:3000"}},
			TLS: &TLS{Mode: "internal"}, AccessLog: "site"},
		{ID: "site-1-mount", Domains: []string{"mount.example.test"}, Kind: "reverse_proxy", Upstreams: []Upstream{{Dial: "127.0.0.1:3000"}},
			TLS: &TLS{Mode: "internal"}, AccessLog: "site"},
	}}
}

func dialsOf(t *testing.T, cfg any, id string) string {
	t.Helper()
	node := findID(cfg, id)
	if node == nil {
		t.Fatalf("handler %s missing", id)
	}
	return mustJSON(node["upstreams"])
}

func TestSetUpstreamsSwapsAllNumericGroupsAndMarkedFallbacks(t *testing.T) {
	m, fc, fs := setup(t)
	writeTestCA(t, fs)
	if _, err := m.Apply(context.Background(), multiGroupPayload(), stream()); err != nil {
		t.Fatal(err)
	}
	if err := m.SetUpstreams(context.Background(), "site", []string{"127.0.0.1:3001"}); err != nil {
		t.Fatal(err)
	}
	if fc.loads != 2 || fc.patches != 0 {
		t.Fatalf("loads=%d patches=%d, want one additional atomic load", fc.loads, fc.patches)
	}
	for _, id := range []string{
		UpstreamsID("site"),
		UpstreamsID("site-1"),
		FallbackUpstreamsID("site"),
		FallbackUpstreamsID("site-1"),
	} {
		if got := dialsOf(t, fc.cfg, id); got != `[{"dial":"127.0.0.1:3001"}]` {
			t.Errorf("%s upstreams = %s", id, got)
		}
	}
	for _, id := range []string{
		UpstreamsID("site-2"),
		UpstreamsID("site-1-svc-admin"),
		UpstreamsID("site-extra"),
		UpstreamsID("site-1-mount"),
	} {
		if got := dialsOf(t, fc.cfg, id); got != `[{"dial":"127.0.0.1:3000"}]` {
			t.Errorf("%s should be untouched, upstreams = %s", id, got)
		}
	}
	b, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	if got := strings.Count(string(b), "127.0.0.1:3001"); got != 4 {
		t.Errorf("bootstrap new dial count = %d, want 4", got)
	}
}

func TestSetUpstreamsRejectsMissingMarkerOnSecondaryFallback(t *testing.T) {
	m, fc, fs := setup(t)
	writeTestCA(t, fs)
	if _, err := m.Apply(context.Background(), multiGroupPayload(), stream()); err != nil {
		t.Fatal(err)
	}
	fallback := findID(fc.cfg, FallbackUpstreamsID("site-1"))
	if fallback == nil {
		t.Fatal("secondary fallback handler missing")
	}
	delete(fallback, "@id")

	err := m.SetUpstreams(context.Background(), "site", []string{"127.0.0.1:3001"})
	if err == nil || !strings.Contains(err.Error(), "swap marker") {
		t.Fatalf("secondary legacy fallback accepted: %v", err)
	}
	if fc.loads != 1 || fc.patches != 0 {
		t.Fatalf("refused swap changed config: loads=%d patches=%d", fc.loads, fc.patches)
	}
	if got := dialsOf(t, fc.cfg, UpstreamsID("site")); got != `[{"dial":"127.0.0.1:3000"}]` {
		t.Fatalf("primary changed before refusal: %s", got)
	}
}

func TestSetUpstreamsMultiGroupRollsBackOnPersistError(t *testing.T) {
	m, fc, fs := setup(t)
	writeTestCA(t, fs)
	if _, err := m.Apply(context.Background(), multiGroupPayload(), stream()); err != nil {
		t.Fatal(err)
	}
	priorBootstrap, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	m.persistSwap = func([]byte) (bool, error) { return false, errors.New("disk full") }

	err := m.SetUpstreams(context.Background(), "site", []string{"127.0.0.1:3001"})
	if err == nil || !strings.Contains(err.Error(), "rolled back") {
		t.Fatalf("error = %v", err)
	}
	if fc.loads != 3 || fc.patches != 0 {
		t.Fatalf("loads=%d patches=%d, want swap and rollback loads", fc.loads, fc.patches)
	}
	for _, id := range []string{
		UpstreamsID("site"),
		UpstreamsID("site-1"),
		FallbackUpstreamsID("site"),
		FallbackUpstreamsID("site-1"),
	} {
		if got := dialsOf(t, fc.cfg, id); got != `[{"dial":"127.0.0.1:3000"}]` {
			t.Errorf("%s not rolled back: %s", id, got)
		}
	}
	after, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	if string(after) != string(priorBootstrap) {
		t.Fatal("bootstrap.json was not restored")
	}
}

func TestSetUpstreamsMultiGroupReportsRollbackFailure(t *testing.T) {
	m, fc, fs := setup(t)
	writeTestCA(t, fs)
	if _, err := m.Apply(context.Background(), multiGroupPayload(), stream()); err != nil {
		t.Fatal(err)
	}
	priorBootstrap, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	m.persistSwap = func([]byte) (bool, error) { return false, errors.New("disk full") }
	fc.failLoadAt = 3

	err := m.SetUpstreams(context.Background(), "site", []string{"127.0.0.1:3001"})
	if err == nil || !strings.Contains(err.Error(), "rollback failed") || !strings.Contains(err.Error(), "running config") {
		t.Fatalf("rollback error not reported: %v", err)
	}
	if fc.patches != 0 {
		t.Fatalf("patches = %d", fc.patches)
	}
	after, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	if string(after) != string(priorBootstrap) {
		t.Fatal("bootstrap.json was not restored")
	}
}
