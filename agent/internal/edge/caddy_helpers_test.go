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

// writeCaddyConfig canonicalizes cfg, validates it with bin and returns the written config file path.
func writeCaddyConfig(t *testing.T, bin string, cfg obj) string {
	t.Helper()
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
	return configFile
}

// startCaddy runs caddy with configFile until the test ends and returns its captured output.
func startCaddy(t *testing.T, bin, configFile string) *syncBuffer {
	t.Helper()
	cmd := exec.Command(bin, "run", "--config", configFile)
	cmd.Env = append(os.Environ(), "HOME="+t.TempDir(), "XDG_DATA_HOME="+t.TempDir())
	out := &syncBuffer{}
	cmd.Stdout, cmd.Stderr = out, out
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { cmd.Process.Kill(); cmd.Wait() })
	return out
}

// proxyGet sends a PROXY-protocol HTTPS request to local with the chosen SNI/host and optional client certificate.
func proxyGet(local localedge.Config, serverName, host string, cert *tls.Certificate, out *syncBuffer) (int, string, error) {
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
