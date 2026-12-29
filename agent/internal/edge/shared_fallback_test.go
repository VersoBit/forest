package edge

import (
	"context"
	"encoding/json"
	"errors"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/hostfs"
)

func fallbackPayload() Payload {
	return Payload{Sites: []Site{
		{ID: "origin", Domains: []string{"origin.example.test"}, Kind: "reverse_proxy", Upstreams: []Upstream{{Dial: "127.0.0.1:3000"}},
			TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/origin.pem"}, AccessLog: "origin",
			RequestHeaders:      map[string]string{"X-Origin-Peer": "{http.request.remote.host}"},
			SharedFallbackHosts: []string{"*.tenant.example.test"}},
		{ID: "other", Domains: []string{"other.example.test"}, Kind: "static", Root: "/srv/other", TLS: &TLS{Mode: "internal"}},
		{ID: "shop", Domains: []string{"shop.example.test"}, RedirectDomains: []string{"www.shop.example.test"}, Kind: "static", Root: "/srv/shop", TLS: &TLS{Mode: "internal"}},
		{ID: "wild", Domains: []string{"*.wild.example.test"}, Kind: "static", Root: "/srv/wild", TLS: &TLS{Mode: "internal"}},
	}}
}

func decodeRendered(t *testing.T, p Payload) map[string]any {
	t.Helper()
	cfg, err := Render(p, "/etc/forest/certs")
	if err != nil {
		t.Fatal(err)
	}
	b, err := json.Marshal(cfg)
	if err != nil {
		t.Fatal(err)
	}
	var raw map[string]any
	if err := json.Unmarshal(b, &raw); err != nil {
		t.Fatal(err)
	}
	return raw
}

func serverOf(t *testing.T, raw map[string]any, name string) map[string]any {
	t.Helper()
	apps := raw["apps"].(map[string]any)
	servers := apps["http"].(map[string]any)["servers"].(map[string]any)
	srv, ok := servers[name].(map[string]any)
	if !ok {
		t.Fatalf("server %s missing", name)
	}
	return srv
}

func TestRenderSharedFallbackBounded(t *testing.T) {
	raw := decodeRendered(t, fallbackPayload())
	srv := serverOf(t, raw, "forest")
	if srv["strict_sni_host"] != false {
		t.Fatalf("strict_sni_host = %v", srv["strict_sni_host"])
	}
	routes := srv["routes"].([]any)
	last := routes[len(routes)-1].(map[string]any)
	if last["@id"] != FallbackRouteID("origin") {
		t.Fatalf("last route = %v", last["@id"])
	}
	match := last["match"].([]any)[0].(map[string]any)
	if match["expression"] != `{http.request.tls.server_name} == "origin.example.test"` {
		t.Fatalf("fallback expression = %v", match["expression"])
	}
	if got, _ := json.Marshal(match["host"]); string(got) != `["*.tenant.example.test"]` {
		t.Fatalf("fallback host = %s", got)
	}
	notHosts := match["not"].([]any)[0].(map[string]any)["host"].([]any)
	wantKnown := []string{"*.wild.example.test", "origin.example.test", "other.example.test", "shop.example.test", "www.shop.example.test"}
	if got, _ := json.Marshal(notHosts); string(got) != mustJSON(wantKnown) {
		t.Fatalf("known hosts exclusion = %s", got)
	}

	// The canonical normal route requires SNI == Host while fallback exists, and keeps the primary upstream id.
	normal := mustFindRoute(t, routes, RouteID("origin"))
	normalMatch := normal["match"].([]any)[0].(map[string]any)
	if normalMatch["expression"] != "{http.request.tls.server_name} == {http.request.host}" {
		t.Fatalf("normal expression = %v", normalMatch["expression"])
	}
	if findConfigObject(normal, UpstreamsID("origin")) == nil {
		t.Fatal("normal route lost its primary upstream handler")
	}
	// Redirect routes are normal TLS routes too.
	foundRedirect := false
	for _, r := range routes {
		route := r.(map[string]any)
		bs, _ := json.Marshal(route["match"])
		if strings.Contains(string(bs), "www.shop.example.test") && route["@id"] == nil {
			rm := route["match"].([]any)[0].(map[string]any)
			if rm["expression"] != "{http.request.tls.server_name} == {http.request.host}" {
				t.Fatalf("redirect route expression = %v", rm["expression"])
			}
			foundRedirect = true
		}
	}
	if !foundRedirect {
		t.Fatal("redirect route not found")
	}

	// Fallback handlers are cloned with unique ids and the route-scoped access logger.
	fbJSON, _ := json.Marshal(last)
	if !strings.Contains(string(fbJSON), `"@id":"`+FallbackUpstreamsID("origin")+`"`) {
		t.Fatalf("fallback upstream id missing: %s", fbJSON)
	}
	if !strings.Contains(string(fbJSON), `"X-Origin-Peer":["{http.request.remote.host}"]`) {
		t.Fatalf("fallback handler lost the compiled request header: %s", fbJSON)
	}
	if strings.Contains(string(fbJSON), `"@id":"`+UpstreamsID("origin")+`"`) || strings.Contains(string(fbJSON), `"@id":"`+RouteID("origin")+`"`) {
		t.Fatalf("fallback route kept a duplicate @id: %s", fbJSON)
	}
	handle := last["handle"].([]any)
	if len(handle) < 2 {
		t.Fatalf("fallback handle = %v", handle)
	}
	vars := handle[0].(map[string]any)
	if vars["handler"] != "vars" || mustJSON(vars["access_logger_names"]) != `["forest-access-origin"]` {
		t.Fatalf("fallback vars = %v", vars)
	}
	if handle[1].(map[string]any)["handler"] != "subroute" {
		t.Fatalf("fallback subroute = %v", handle[1])
	}

	logs := srv["logs"].(map[string]any)
	if logs["skip_unmapped_hosts"] != false {
		t.Fatalf("server logs skip_unmapped_hosts = %v", logs["skip_unmapped_hosts"])
	}
	skip := srv["automatic_https"].(map[string]any)["skip_certificates"].([]any)
	if mustJSON(skip) != `["*.tenant.example.test"]` {
		t.Fatalf("skip_certificates = %s", mustJSON(skip))
	}
	if _, ok := raw["logging"].(map[string]any)["logs"].(map[string]any)["forest-access-origin"]; !ok {
		t.Fatal("access logger missing")
	}
}

func TestRenderSharedFallbackAnyHost(t *testing.T) {
	p := Payload{Sites: []Site{{
		ID: "origin", Domains: []string{"origin.example.test"}, Kind: "reverse_proxy", Upstreams: []Upstream{{Dial: "127.0.0.1:3000"}},
		TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/origin.pem"}, SharedFallbackAnyHost: true,
	}}}
	raw := decodeRendered(t, p)
	srv := serverOf(t, raw, "forest")
	last := srv["routes"].([]any)[len(srv["routes"].([]any))-1].(map[string]any)
	if last["@id"] != FallbackRouteID("origin") {
		t.Fatalf("last route = %v", last["@id"])
	}
	match := last["match"].([]any)[0].(map[string]any)
	if _, ok := match["host"]; ok {
		t.Fatalf("any_host fallback must not have a host matcher: %v", match)
	}
	if match["expression"] != `{http.request.tls.server_name} == "origin.example.test"` {
		t.Fatalf("expression = %v", match["expression"])
	}
	if _, ok := srv["automatic_https"]; ok {
		t.Fatalf("unexpected skip_certificates: %v", srv["automatic_https"])
	}
}

func TestRenderSharedFallbackValidation(t *testing.T) {
	base := func(s Site) Payload { return Payload{Sites: []Site{s}} }
	for name, p := range map[string]Payload{
		"no client ca":       base(Site{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", SharedFallbackAnyHost: true}),
		"both":               base(Site{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{ClientCAFile: "/etc/forest/trust/a.pem"}, SharedFallbackAnyHost: true, SharedFallbackHosts: []string{"*.t.test"}}),
		"tls off":            base(Site{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "off", ClientCAFile: "/etc/forest/trust/a.pem"}, SharedFallbackAnyHost: true}),
		"wildcard domain":    base(Site{ID: "a", Domains: []string{"*.a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/a.pem"}, SharedFallbackAnyHost: true}),
		"two domains":        base(Site{ID: "a", Domains: []string{"a.test", "b.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/a.pem"}, SharedFallbackAnyHost: true}),
		"redirects":          base(Site{ID: "a", Domains: []string{"a.test"}, RedirectDomains: []string{"www.a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/a.pem"}, SharedFallbackAnyHost: true}),
		"bad wildcard":       base(Site{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/a.pem"}, SharedFallbackHosts: []string{"*.test"}}),
		"duplicate wildcard": base(Site{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/a.pem"}, SharedFallbackHosts: []string{"*.t.test", "*.t.test"}}),
		"two any hosts": {Sites: []Site{
			{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/a.pem"}, SharedFallbackAnyHost: true},
			{ID: "b", Domains: []string{"b.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/b.pem"}, SharedFallbackAnyHost: true},
		}},
	} {
		if _, err := Render(p, "/etc/forest/certs"); err == nil {
			t.Errorf("%s: expected error", name)
		}
	}
}

func TestSetUpstreamsAtomicallySwapsPrimaryAndFallback(t *testing.T) {
	m, fc, fs := setup(t)
	writeTestCA(t, fs)
	if _, err := m.Apply(context.Background(), fallbackPayload(), stream()); err != nil {
		t.Fatal(err)
	}
	if err := m.SetUpstreams(context.Background(), "origin", []string{"127.0.0.1:3001"}); err != nil {
		t.Fatal(err)
	}
	if fc.loads != 2 || fc.patches != 0 {
		t.Fatalf("loads=%d patches=%d, want one additional atomic load", fc.loads, fc.patches)
	}
	for _, id := range []string{UpstreamsID("origin"), FallbackUpstreamsID("origin")} {
		node := findConfigObject(fc.cfg, id)
		if node == nil {
			t.Fatalf("missing handler %s", id)
		}
		if got := mustJSON(node["upstreams"]); got != `[{"dial":"127.0.0.1:3001"}]` {
			t.Fatalf("%s upstreams = %s", id, got)
		}
	}
	b, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	if strings.Count(string(b), "127.0.0.1:3001") < 1 || strings.Contains(string(b), "127.0.0.1:3000") {
		t.Fatalf("bootstrap not updated for both handlers: %s", b)
	}
}

func TestSetUpstreamsRefusesLegacyFallbackWithoutMarker(t *testing.T) {
	m, fc, fs := setup(t)
	writeTestCA(t, fs)
	if _, err := m.Apply(context.Background(), fallbackPayload(), stream()); err != nil {
		t.Fatal(err)
	}
	fallback := findConfigObject(fc.cfg, FallbackUpstreamsID("origin"))
	if fallback == nil {
		t.Fatal("fallback handler missing")
	}
	delete(fallback, "@id")
	err := m.SetUpstreams(context.Background(), "origin", []string{"127.0.0.1:3001"})
	if err == nil || !strings.Contains(err.Error(), "swap marker") {
		t.Fatalf("legacy fallback accepted: %v", err)
	}
	if fc.loads != 1 || fc.patches != 0 {
		t.Fatalf("legacy fallback changed config: loads=%d patches=%d", fc.loads, fc.patches)
	}
}

func TestSetUpstreamsRollsBackRunningAndBootstrapOnPersistError(t *testing.T) {
	m, fc, fs := setup(t)
	writeTestCA(t, fs)
	if _, err := m.Apply(context.Background(), fallbackPayload(), stream()); err != nil {
		t.Fatal(err)
	}
	priorBootstrap, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	m.persistSwap = func([]byte) (bool, error) { return false, errors.New("disk full") }

	err := m.SetUpstreams(context.Background(), "origin", []string{"127.0.0.1:3001"})
	if err == nil || !strings.Contains(err.Error(), "disk full") || !strings.Contains(err.Error(), "rolled back") {
		t.Fatalf("error = %v", err)
	}
	if fc.loads != 3 {
		t.Fatalf("loads = %d, want swap + rollback loads", fc.loads)
	}
	for _, id := range []string{UpstreamsID("origin"), FallbackUpstreamsID("origin")} {
		node := findConfigObject(fc.cfg, id)
		if got := mustJSON(node["upstreams"]); got != `[{"dial":"127.0.0.1:3000"}]` {
			t.Fatalf("running %s not rolled back: %s", id, got)
		}
	}
	after, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	if string(after) != string(priorBootstrap) || strings.Contains(string(after), "127.0.0.1:3001") {
		t.Fatal("bootstrap.json was not restored")
	}
}

func TestSetUpstreamsReportsRollbackFailure(t *testing.T) {
	m, fc, fs := setup(t)
	writeTestCA(t, fs)
	if _, err := m.Apply(context.Background(), fallbackPayload(), stream()); err != nil {
		t.Fatal(err)
	}
	priorBootstrap, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	m.persistSwap = func([]byte) (bool, error) { return false, errors.New("disk full") }
	fc.failLoadAt = 3 // the swap load succeeds; the recovery load fails

	err := m.SetUpstreams(context.Background(), "origin", []string{"127.0.0.1:3001"})
	if err == nil || !strings.Contains(err.Error(), "rollback failed") || !strings.Contains(err.Error(), "running config") {
		t.Fatalf("rollback error not reported: %v", err)
	}
	after, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	if string(after) != string(priorBootstrap) {
		t.Fatal("bootstrap.json was not restored even though Caddy rollback failed")
	}
}

func writeTestCA(t *testing.T, fs hostfs.FS) {
	t.Helper()
	if _, err := fs.WriteFile("/etc/forest/trust/origin.pem", newTestPKI(t).caPEM, 0o644); err != nil {
		t.Fatal(err)
	}
}

func mustFindRoute(t *testing.T, routes []any, id string) map[string]any {
	t.Helper()
	for _, r := range routes {
		m, ok := r.(map[string]any)
		if ok && m["@id"] == id {
			return m
		}
	}
	t.Fatalf("route %s not found", id)
	return nil
}
