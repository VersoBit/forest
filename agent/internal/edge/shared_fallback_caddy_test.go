package edge

import (
	"bufio"
	"crypto/tls"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"testing"
	"time"

	"github.com/VersoBit/forest/agent/internal/localedge"
)

func TestSharedFallbackWithLocalCaddy(t *testing.T) {
	bin := os.Getenv("FOREST_CADDY_BIN")
	if bin == "" {
		t.Skip("FOREST_CADDY_BIN not set")
	}

	for _, anyHost := range []bool{false, true} {
		name := "bounded"
		if anyHost {
			name = "any_host"
		}
		t.Run(name, func(t *testing.T) {
			pki := newTestPKI(t)
			caFile := filepath.Join(t.TempDir(), "origin-pull.pem")
			if err := os.WriteFile(caFile, pki.caPEM, 0o600); err != nil {
				t.Fatal(err)
			}
			client := pki.issue(t, "origin-pull-client", nil, false)
			certDir := t.TempDir()
			writeCert := func(name string, hosts []string) {
				cert, key := pki.issuePEM(t, hosts[0], hosts, true)
				if err := os.WriteFile(filepath.Join(certDir, name+".crt"), cert, 0o600); err != nil {
					t.Fatal(err)
				}
				if err := os.WriteFile(filepath.Join(certDir, name+".key"), key, 0o600); err != nil {
					t.Fatal(err)
				}
			}
			writeCert("origin", []string{"origin.example.test"})
			writeCert("known", []string{"known.tenant.example.test"})
			root := func(body string) string {
				dir := t.TempDir()
				if err := os.WriteFile(filepath.Join(dir, "index.html"), []byte(body), 0o644); err != nil {
					t.Fatal(err)
				}
				return dir
			}

			originSite := Site{ID: "origin", Domains: []string{"origin.example.test"}, Kind: "static", Root: root("origin"),
				TLS:       &TLS{Mode: "custom", CertName: "origin", ClientCAFile: "/etc/forest/trust/origin-pull.pem"},
				AccessLog: "origin"}
			if anyHost {
				originSite.SharedFallbackAnyHost = true
			} else {
				originSite.SharedFallbackHosts = []string{"*.tenant.example.test"}
			}
			local := localedge.Config{Enabled: true, Addr: "127.0.0.1", HTTPPort: freePort(t), HTTPSPort: freePort(t), Trust: "127.0.0.0/8"}
			p := Payload{LocalEdge: local, Sites: []Site{
				originSite,
				{ID: "known", Domains: []string{"known.tenant.example.test"}, Kind: "static", Root: root("known"),
					TLS: &TLS{Mode: "custom", CertName: "known"}},
			}}
			cfg, err := Render(p, certDir)
			if err != nil {
				t.Fatal(err)
			}
			replaceString(cfg, "/etc/forest/trust/origin-pull.pem", caFile)
			replaceString(cfg, AccessLogPath("origin"), filepath.Join(t.TempDir(), "origin.log"))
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

			get := func(serverName, host string, cert *tls.Certificate) (int, string, error) {
				var conn net.Conn
				var err error
				for i := 0; i < 60; i++ {
					if conn, err = net.Dial("tcp", local.HTTPSListen()); err == nil {
						break
					}
					time.Sleep(100 * time.Millisecond)
				}
				if err != nil {
					return 0, "", fmt.Errorf("%w\n%s", err, out.String())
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
					return 0, "", err
				}
				fmt.Fprintf(tconn, "GET / HTTP/1.1\r\nHost: %s\r\nConnection: close\r\n\r\n", host)
				resp, err := http.ReadResponse(bufio.NewReader(tconn), nil)
				if err != nil {
					return 0, "", err
				}
				defer resp.Body.Close()
				body, _ := io.ReadAll(resp.Body)
				return resp.StatusCode, string(body), nil
			}

			// Canonical origin with its own Host reaches the normal route.
			if status, body, err := get("origin.example.test", "origin.example.test", &client); err != nil || status != 200 || body != "origin" {
				t.Fatalf("canonical route: %d %q %v", status, body, err)
			}
			// Without a client certificate the canonical SNI is refused.
			if _, _, err := get("origin.example.test", "fallback.tenant.example.test", nil); err == nil {
				t.Fatal("fallback accepted without client certificate")
			}
			// Other Hosts reach the fallback with the canonical SNI and client certificate (bounded or any_host).
			if status, body, err := get("origin.example.test", "fallback.tenant.example.test", &client); err != nil || status != 200 || body != "origin" {
				t.Fatalf("fallback route: %d %q %v\n%s", status, body, err, out.String())
			}
			if anyHost {
				if status, body, err := get("origin.example.test", "anything.other.test", &client); err != nil || status != 200 || body != "origin" {
					t.Fatalf("any_host fallback: %d %q %v", status, body, err)
				}
			} else if status, body, err := get("origin.example.test", "anything.other.test", &client); err == nil && status == 200 && body == "origin" {
				t.Fatal("bounded fallback answered a host outside its wildcard list")
			}
			// A known routed host is never dispatched to the fallback.
			if status, body, err := get("origin.example.test", "known.tenant.example.test", &client); err == nil && status == 200 && body == "origin" {
				t.Fatalf("fallback answered a known routed host: %d %q", status, body)
			}
			// Cross-host dispatch to the known site is refused too.
			if status, body, err := get("known.tenant.example.test", "fallback.tenant.example.test", nil); err == nil && status == 200 && body == "known" {
				t.Fatalf("normal route dispatched cross-host: %d %q", status, body)
			}
			if status, body, err := get("known.tenant.example.test", "known.tenant.example.test", nil); err != nil || status != 200 || body != "known" {
				t.Fatalf("known site route: %d %q %v", status, body, err)
			}
		})
	}
}
