package edge

import (
	"testing"
)

func TestRenderPrioritizesExactBeforeWildcardOnTLSAndHTTP(t *testing.T) {
	p := Payload{Sites: []Site{
		{ID: "a-tls-wild", Domains: []string{"*.wild.example.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal"}},
		{ID: "b-wild-plain", Domains: []string{"*.plain-wild.example.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "off"}},
		{ID: "m-tls-exact", Domains: []string{"m.example.test"}, RedirectDomains: []string{"www.m.example.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal"}},
		{ID: "z-plain-exact", Domains: []string{"z.example.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "off"}},
	}}
	raw := decodeRendered(t, p)

	tlsRoutes := serverOf(t, raw, "forest")["routes"].([]any)
	if len(tlsRoutes) != 3 {
		t.Fatalf("tls routes = %d", len(tlsRoutes))
	}
	wantTLS := []string{
		`www.m.example.test`, // redirect route: exact alias precedes wildcards
		`forest-site-m-tls-exact`,
		`forest-site-a-tls-wild`,
	}
	for i, want := range wantTLS {
		got := routeLabel(t, tlsRoutes[i])
		if got != want {
			t.Errorf("tls route %d = %s, want %s", i, got, want)
		}
	}

	plainRoutes := serverOf(t, raw, "forest_http")["routes"].([]any)
	if len(plainRoutes) != 2 {
		t.Fatalf("plain routes = %d", len(plainRoutes))
	}
	if got := routeLabel(t, plainRoutes[0]); got != "forest-site-z-plain-exact" {
		t.Errorf("plain route 0 = %s, want exact route", got)
	}
	if got := routeLabel(t, plainRoutes[1]); got != "forest-site-b-wild-plain" {
		t.Errorf("plain route 1 = %s, want wildcard route", got)
	}
}

func routeLabel(t *testing.T, route any) string {
	t.Helper()
	m, ok := route.(map[string]any)
	if !ok {
		t.Fatalf("route not an object: %v", route)
	}
	if id, ok := m["@id"].(string); ok {
		return id
	}
	match := m["match"].([]any)[0].(map[string]any)
	hosts := match["host"].([]any)
	return hosts[0].(string)
}
