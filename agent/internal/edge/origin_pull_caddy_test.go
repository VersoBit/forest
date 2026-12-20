package edge

import (
	"bufio"
	"crypto/tls"
	"fmt"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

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
	b, err := canonical(cfg)
	if err != nil {
		t.Fatal(err)
	}
	configFile := filepath.Join(t.TempDir(), "caddy.json")
	if err := os.WriteFile(configFile, b, 0o600); err != nil {
		t.Fatal(err)
	}
	if out, err := exec.Command(bin, "validate", "--config", configFile).CombinedOutput(); err != nil {
		t.Fatalf("caddy validate: %v\n%s", err, out)
	}

	cmd := exec.Command(bin, "run", "--config", configFile)
	cmd.Env = append(os.Environ(), "HOME="+t.TempDir(), "XDG_DATA_HOME="+t.TempDir())
	out := &syncBuffer{}
	cmd.Stdout, cmd.Stderr = out, out
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { cmd.Process.Kill(); cmd.Wait() })

	get := func(serverName, host string, cert *tls.Certificate) (*http.Response, error) {
		var conn net.Conn
		var err error
		for i := 0; i < 60; i++ {
			if conn, err = net.Dial("tcp", local.HTTPSListen()); err == nil {
				break
			}
			time.Sleep(100 * time.Millisecond)
		}
		if err != nil {
			return nil, fmt.Errorf("%w\n%s", err, out.String())
		}
		defer conn.Close()
		conn.SetDeadline(time.Now().Add(5 * time.Second))
		fmt.Fprint(conn, "PROXY TCP4 203.0.113.7 127.0.0.1 50000 443\r\n")
		tcfg := &tls.Config{ServerName: serverName, InsecureSkipVerify: true}
		if cert != nil {
			tcfg.Certificates = []tls.Certificate{*cert}
		}
		tconn := tls.Client(conn, tcfg)
		if err := tconn.Handshake(); err != nil {
			return nil, err
		}
		fmt.Fprintf(tconn, "GET / HTTP/1.1\r\nHost: %s\r\nConnection: close\r\n\r\n", host)
		return http.ReadResponse(bufio.NewReader(tconn), nil)
	}

	// A protected exact host requires a client certificate signed by the configured CA.
	if _, err := get("protected.example.test", "protected.example.test", nil); err == nil {
		t.Fatal("protected host accepted a client without a certificate")
	}
	if _, err := get("protected.example.test", "protected.example.test", &untrusted); err == nil {
		t.Fatal("protected host accepted an untrusted client certificate")
	}
	if r, err := get("protected.example.test", "protected.example.test", &client); err != nil || r.StatusCode != http.StatusOK {
		t.Fatalf("protected host with trusted client: %v %v", r, err)
	}

	// The wildcard protected host requires the certificate too.
	if _, err := get("tenant.wild.example.test", "tenant.wild.example.test", nil); err == nil {
		t.Fatal("wildcard host accepted a client without a certificate")
	}
	if r, err := get("tenant.wild.example.test", "tenant.wild.example.test", &client); err != nil || r.StatusCode != http.StatusOK {
		t.Fatalf("wildcard host with trusted client: %v %v", r, err)
	}

	// The explicitly unprotected exact host under the wildcard stays on ordinary TLS.
	if r, err := get("api.wild.example.test", "api.wild.example.test", nil); err != nil || r.StatusCode != http.StatusOK {
		t.Fatalf("unprotected exact host: %v %v\n%s", r, err, out.String())
	}

	// Cross-host dispatch with a different Host header is refused (strict_sni_host).
	if r, err := get("protected.example.test", "api.wild.example.test", &client); err == nil && r.StatusCode == http.StatusOK {
		t.Fatalf("cross-host dispatch accepted: %v", r)
	}
}
