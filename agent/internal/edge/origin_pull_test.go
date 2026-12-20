package edge

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"math/big"
	"strings"
	"testing"
	"time"
)

func TestRenderOriginPullClientAuthentication(t *testing.T) {
	cfg, err := Render(Payload{Sites: []Site{
		{ID: "exact", Domains: []string{"exact.example.test"}, RedirectDomains: []string{"www.exact.example.test"}, Kind: "static", Root: "/srv/exact", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/exact.pem"}},
		{ID: "wild", Domains: []string{"*.wild.example.test"}, Kind: "static", Root: "/srv/wild", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/wild.pem"}},
		{ID: "plain", Domains: []string{"api.wild.example.test"}, Kind: "static", Root: "/srv/plain", TLS: &TLS{Mode: "internal"}},
		{ID: "other", Domains: []string{"other.example.test"}, Kind: "static", Root: "/srv/other", TLS: &TLS{Mode: "internal"}},
	}}, "/etc/forest/certs")
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(cfg)
	var got struct {
		Apps struct {
			HTTP struct {
				Servers map[string]struct {
					StrictSNIHost       bool             `json:"strict_sni_host"`
					TLSConnectionPolicy []map[string]any `json:"tls_connection_policies"`
				} `json:"servers"`
			} `json:"http"`
		} `json:"apps"`
	}
	if err := json.Unmarshal(b, &got); err != nil {
		t.Fatal(err)
	}
	srv := got.Apps.HTTP.Servers["forest"]
	if !srv.StrictSNIHost {
		t.Fatalf("strict_sni_host = false: %s", b)
	}
	if len(srv.TLSConnectionPolicy) != 4 {
		t.Fatalf("policies = %v", srv.TLSConnectionPolicy)
	}
	wantSNI := []string{
		`{"sni":["exact.example.test","www.exact.example.test"]}`,
		`{"sni":["api.wild.example.test"]}`,
		`{"sni":["*.wild.example.test"]}`,
	}
	for i, want := range wantSNI {
		m, _ := json.Marshal(srv.TLSConnectionPolicy[i]["match"])
		if string(m) != want {
			t.Errorf("policy %d match = %s, want %s", i, m, want)
		}
	}
	if _, plain := srv.TLSConnectionPolicy[1]["client_authentication"]; plain {
		t.Errorf("explicit unprotected exact host must stay on ordinary TLS: %v", srv.TLSConnectionPolicy[1])
	}
	for _, i := range []int{0, 2} {
		auth, _ := json.Marshal(srv.TLSConnectionPolicy[i]["client_authentication"])
		if !contains(string(auth), `"mode":"require_and_verify"`) || !contains(string(auth), `"provider":"file"`) {
			t.Errorf("policy %d client auth = %s", i, auth)
		}
	}
	if len(srv.TLSConnectionPolicy[3]) != 0 {
		t.Errorf("trailing policy must be empty: %v", srv.TLSConnectionPolicy[3])
	}
	m, _ := json.Marshal(srv.TLSConnectionPolicy[0]["client_authentication"])
	if !contains(string(m), `"pem_files":["/etc/forest/trust/exact.pem"]`) {
		t.Errorf("exact policy CA = %s", m)
	}
	m, _ = json.Marshal(srv.TLSConnectionPolicy[2]["client_authentication"])
	if !contains(string(m), `"pem_files":["/etc/forest/trust/wild.pem"]`) {
		t.Errorf("wildcard policy CA = %s", m)
	}
}

func TestRenderOriginPullValidation(t *testing.T) {
	for name, p := range map[string]Payload{
		"bad path":       {Sites: []Site{{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/certs/a.pem"}}}},
		"uppercase":      {Sites: []Site{{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/Origin.pem"}}}},
		"newline":        {Sites: []Site{{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/a.pem\n"}}}},
		"tls off":        {Sites: []Site{{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/r", TLS: &TLS{Mode: "off", ClientCAFile: "/etc/forest/trust/a.pem"}}}},
		"mixed hosts":    {Sites: []Site{{ID: "a", Domains: []string{"a.test", "*.b.test"}, Kind: "static", Root: "/r"}}},
		"mixed redirect": {Sites: []Site{{ID: "a", Domains: []string{"*.a.test"}, RedirectDomains: []string{"www.a.test"}, Kind: "static", Root: "/r"}}},
	} {
		if _, err := Render(p, "/etc/forest/certs"); err == nil {
			t.Errorf("%s: expected error", name)
		}
	}
}

func TestApplyVerifiesClientCAOnHost(t *testing.T) {
	m, fc, fs := setup(t)
	p := Payload{Sites: []Site{{ID: "a", Domains: []string{"a.test"}, Kind: "static", Root: "/srv/a", TLS: &TLS{Mode: "internal", ClientCAFile: "/etc/forest/trust/origin.pem"}}}}

	if _, err := m.Apply(context.Background(), p, stream()); err == nil {
		t.Fatal("missing CA bundle accepted")
	}
	if fc.loads != 0 {
		t.Fatalf("caddy loaded with missing CA: loads=%d", fc.loads)
	}
	if _, err := fs.WriteFile("/etc/forest/trust/origin.pem", []byte("not a certificate\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Apply(context.Background(), p, stream()); err == nil {
		t.Fatal("unusable CA bundle accepted")
	}
	if fc.loads != 0 {
		t.Fatalf("caddy loaded with unusable CA: loads=%d", fc.loads)
	}
	leaf, _ := selfSigned(t, time.Now().Add(24*time.Hour))
	if _, err := fs.WriteFile("/etc/forest/trust/origin.pem", []byte(leaf), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Apply(context.Background(), p, stream()); err == nil || !strings.Contains(err.Error(), "Certificate Authority") {
		t.Fatalf("non-CA bundle accepted: %v", err)
	}
	if fc.loads != 0 {
		t.Fatalf("caddy loaded with non-CA leaf: loads=%d", fc.loads)
	}
	pki := newTestPKI(t)
	if _, err := fs.WriteFile("/etc/forest/trust/origin.pem", pki.caPEM, 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := m.Apply(context.Background(), p, stream()); err != nil {
		t.Fatal(err)
	}
	if fc.loads != 1 {
		t.Fatalf("loads = %d", fc.loads)
	}
	b, _ := fs.ReadFile("/etc/forest/caddy/bootstrap.json")
	if !contains(string(b), `"client_authentication"`) || !contains(string(b), `"/etc/forest/trust/origin.pem"`) {
		t.Fatalf("bootstrap missing client authentication: %s", b)
	}
}

func contains(s, sub string) bool {
	for i := 0; i+len(sub) <= len(s); i++ {
		if s[i:i+len(sub)] == sub {
			return true
		}
	}
	return false
}

type testPKI struct {
	caCert *x509.Certificate
	caKey  *ecdsa.PrivateKey
	caPEM  []byte
}

func newTestPKI(t *testing.T) testPKI {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	tpl := &x509.Certificate{
		SerialNumber:          big.NewInt(1),
		Subject:               pkix.Name{CommonName: "Forest Test Origin CA"},
		NotBefore:             time.Now().Add(-time.Hour),
		NotAfter:              time.Now().Add(24 * time.Hour),
		KeyUsage:              x509.KeyUsageCertSign | x509.KeyUsageDigitalSignature,
		BasicConstraintsValid: true,
		IsCA:                  true,
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	cert, err := x509.ParseCertificate(der)
	if err != nil {
		t.Fatal(err)
	}
	return testPKI{caCert: cert, caKey: key, caPEM: pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})}
}

// issue creates a leaf certificate signed by the test CA (ServerAuth for server certificates, ClientAuth for clients).
func (p testPKI) issue(t *testing.T, cn string, dnsNames []string, server bool) tls.Certificate {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	ext := x509.ExtKeyUsageClientAuth
	if server {
		ext = x509.ExtKeyUsageServerAuth
	}
	tpl := &x509.Certificate{
		SerialNumber: big.NewInt(time.Now().UnixNano()),
		Subject:      pkix.Name{CommonName: cn},
		NotBefore:    time.Now().Add(-time.Hour),
		NotAfter:     time.Now().Add(24 * time.Hour),
		KeyUsage:     x509.KeyUsageDigitalSignature | x509.KeyUsageKeyEncipherment,
		ExtKeyUsage:  []x509.ExtKeyUsage{ext},
		DNSNames:     dnsNames,
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, p.caCert, &key.PublicKey, p.caKey)
	if err != nil {
		t.Fatal(err)
	}
	keyDER, err := x509.MarshalECPrivateKey(key)
	if err != nil {
		t.Fatal(err)
	}
	certPEM := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})
	keyPEM := pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyDER})
	pair, err := tls.X509KeyPair(certPEM, keyPEM)
	if err != nil {
		t.Fatal(err)
	}
	return pair
}

func (p testPKI) issuePEM(t *testing.T, cn string, dnsNames []string, server bool) ([]byte, []byte) {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	ext := x509.ExtKeyUsageClientAuth
	if server {
		ext = x509.ExtKeyUsageServerAuth
	}
	tpl := &x509.Certificate{
		SerialNumber: big.NewInt(time.Now().UnixNano()),
		Subject:      pkix.Name{CommonName: cn},
		NotBefore:    time.Now().Add(-time.Hour),
		NotAfter:     time.Now().Add(24 * time.Hour),
		KeyUsage:     x509.KeyUsageDigitalSignature | x509.KeyUsageKeyEncipherment,
		ExtKeyUsage:  []x509.ExtKeyUsage{ext},
		DNSNames:     dnsNames,
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, p.caCert, &key.PublicKey, p.caKey)
	if err != nil {
		t.Fatal(err)
	}
	keyDER, err := x509.MarshalECPrivateKey(key)
	if err != nil {
		t.Fatal(err)
	}
	return pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}), pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyDER})
}
