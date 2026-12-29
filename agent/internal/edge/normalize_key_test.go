package edge

import (
	"context"
	"crypto/tls"
	"encoding/pem"
	"strings"
	"testing"
	"time"
)

func TestInstallCertKeepsPrivateKeyAfterECParametersBlock(t *testing.T) {
	m, _, fs := setup(t)
	certPEM, keyPEM := selfSigned(t, time.Now().Add(30*24*time.Hour))
	// openssl ecparam -genkey emits EC PARAMETERS before EC PRIVATE KEY; crypto/tls skips the first and
	// uses the second.
	params := string(pem.EncodeToMemory(&pem.Block{Type: "EC PARAMETERS", Bytes: []byte{
		0x06, 0x08, 0x2a, 0x86, 0x48, 0xce, 0x3d, 0x03, 0x01, 0x07,
	}}))
	keyWithParams := params + keyPEM
	if _, err := tls.X509KeyPair([]byte(certPEM), []byte(keyWithParams)); err != nil {
		t.Fatalf("test key pair invalid: %v", err)
	}

	if _, err := m.InstallCert(context.Background(), CertPayload{Name: "params", CertPEM: certPEM, KeyPEM: keyWithParams}, stream()); err != nil {
		t.Fatal(err)
	}
	written, err := fs.ReadFile("/etc/forest/certs/params.key")
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(written), "EC PARAMETERS") || !strings.Contains(string(written), "BEGIN EC PRIVATE KEY") {
		t.Fatalf("written key has wrong PEM block:\n%s", written)
	}
	if _, err := tls.X509KeyPair([]byte(certPEM), written); err != nil {
		t.Fatalf("written key does not parse with its certificate: %v", err)
	}
}
