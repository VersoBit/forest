package edge

import (
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"

	"github.com/VersoBit/forest/agent/internal/localedge"
)

type syncBuffer struct {
	mu sync.Mutex
	b  strings.Builder
}

func (s *syncBuffer) Write(p []byte) (int, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.b.Write(p)
}

func (s *syncBuffer) String() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.b.String()
}

func freePort(t *testing.T) int {
	t.Helper()
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	return l.Addr().(*net.TCPAddr).Port
}

// replaceString deep-replaces a JSON string value in a rendered config (only the test rewrites the on-host CA path to
// a temporary file, never installing anything under /etc).
func replaceString(v any, from, to string) {
	switch x := v.(type) {
	case map[string]any:
		for k, val := range x {
			if s, ok := val.(string); ok && s == from {
				x[k] = to
			} else {
				replaceString(val, from, to)
			}
		}
	case []any:
		for i, val := range x {
			if s, ok := val.(string); ok && s == from {
				x[i] = to
			} else {
				replaceString(val, from, to)
			}
		}
	}
}

func TestOriginPullWithLocalCaddy(t *testing.T) {
	bin := os.Getenv("FOREST_CADDY_BIN")
	if bin == "" {
		t.Skip("FOREST_CADDY_BIN not set")
	}

	pki := newTestPKI(t)
	caFile := filepath.Join(t.TempDir(), "origin-pull.pem")
	if err := os.WriteFile(caFile, pki.caPEM, 0o600); err != nil {
		t.Fatal(err)
	}
	client := pki.issue(t, "origin-pull-client", nil, false)
	untrusted := newTestPKI(t).issue(t, "untrusted-client", nil, false)

	certDir := t.TempDir()
	siteCert := func(name string, hosts []string) {
		cert, key := pki.issuePEM(t, hosts[0], hosts, true)
		if err := os.WriteFile(filepath.Join(certDir, name+".crt"), cert, 0o600); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(certDir, name+".key"), key, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	siteCert("exact", []string{"protected.example.test"})
	siteCert("wild", []string{"*.wild.example.test"})
	siteCert("plain", []string{"api.wild.example.test"})

	staticRoot := func(body string) string {
		dir := t.TempDir()
		if err := os.WriteFile(filepath.Join(dir, "index.html"), []byte(body), 0o644); err != nil {
			t.Fatal(err)
		}
		return dir
	}

	local := localedge.Config{Enabled: true, Addr: "127.0.0.1", HTTPPort: freePort(t), HTTPSPort: freePort(t), Trust: "127.0.0.0/8"}
	p := Payload{
		LocalEdge: local,
		Sites: []Site{
			{ID: "exact", Domains: []string{"protected.example.test"}, Kind: "static", Root: staticRoot("exact"),
				TLS: &TLS{Mode: "custom", CertName: "exact", ClientCAFile: "/etc/forest/trust/origin-pull.pem"}},
			{ID: "wild", Domains: []string{"*.wild.example.test"}, Kind: "static", Root: staticRoot("wild"),
				TLS: &TLS{Mode: "custom", CertName: "wild", ClientCAFile: "/etc/forest/trust/origin-pull.pem"}},
			{ID: "plain", Domains: []string{"api.wild.example.test"}, Kind: "static", Root: staticRoot("plain"),
				TLS: &TLS{Mode: "custom", CertName: "plain"}},
		},
	}
	cfg, err := Render(p, certDir)
	if err != nil {
		t.Fatal(err)
	}
	replaceString(cfg, "/etc/forest/trust/origin-pull.pem", caFile)
	cfg["admin"] = obj{"disabled": true}
	cfg["storage"] = obj{"module": "file_system", "root": t.TempDir()}
	cfg["apps"].(obj)["pki"] = obj{"certificate_authorities": obj{"local": obj{"install_trust": false}}}
	configFile := writeCaddyConfig(t, bin, cfg)
	out := startCaddy(t, bin, configFile)

	// A protected exact host requires a client certificate signed by the configured CA.
	if _, _, err := proxyGet(local, "protected.example.test", "protected.example.test", nil, out); err == nil {
		t.Fatal("protected host accepted a client without a certificate")
	}
	if _, _, err := proxyGet(local, "protected.example.test", "protected.example.test", &untrusted, out); err == nil {
		t.Fatal("protected host accepted an untrusted client certificate")
	}
	if status, _, err := proxyGet(local, "protected.example.test", "protected.example.test", &client, out); err != nil || status != http.StatusOK {
		t.Fatalf("protected host with trusted client: %v %v", status, err)
	}

	// The wildcard protected host requires the certificate too.
	if _, _, err := proxyGet(local, "tenant.wild.example.test", "tenant.wild.example.test", nil, out); err == nil {
		t.Fatal("wildcard host accepted a client without a certificate")
	}
	if status, _, err := proxyGet(local, "tenant.wild.example.test", "tenant.wild.example.test", &client, out); err != nil || status != http.StatusOK {
		t.Fatalf("wildcard host with trusted client: %v %v", status, err)
	}

	// The explicitly unprotected exact host under the wildcard stays on ordinary TLS.
	if status, _, err := proxyGet(local, "api.wild.example.test", "api.wild.example.test", nil, out); err != nil || status != http.StatusOK {
		t.Fatalf("unprotected exact host: %v %v\n%s", status, err, out.String())
	}

	// Cross-host dispatch with a different Host header is refused (strict_sni_host).
	if status, _, err := proxyGet(local, "protected.example.test", "api.wild.example.test", &client, out); err == nil && status == http.StatusOK {
		t.Fatalf("cross-host dispatch accepted: %v", status)
	}
}
