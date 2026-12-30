package system

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func fastRetries(t *testing.T) {
	t.Helper()
	attempts, backoff := DownloadAttempts, DownloadBackoff
	DownloadAttempts, DownloadBackoff = 4, time.Millisecond
	t.Cleanup(func() { DownloadAttempts, DownloadBackoff = attempts, backoff })
}

const presignedQuery = "X-Amz-Credential=AKIASECRETCREDENTIAL&X-Amz-Security-Token=SECRETSESSIONTOKEN&X-Amz-Signature=deadbeefsecret"

func presignedURL(base string) string {
	return strings.Replace(base, "https://", "https://AKIAUSER:supersecret@", 1) + "?" + presignedQuery + "#supersecretfragment"
}

func assertNoURLSecrets(t *testing.T, err error) {
	t.Helper()
	if err == nil {
		t.Fatal("expected an error")
	}
	for _, secret := range []string{
		"X-Amz", "AKIASECRETCREDENTIAL", "SECRETSESSIONTOKEN", "deadbeefsecret", "supersecret", "supersecretfragment",
	} {
		if strings.Contains(err.Error(), secret) {
			t.Errorf("error leaks %q: %s", secret, err)
		}
	}
}

func TestSafeDownloadURL(t *testing.T) {
	for _, tc := range []struct{ in, want string }{
		{"https://user:pass@example.com:8443/path?X-Amz-Signature=secret#frag", "https://example.com:8443/path"},
		{"https://example.com?X-Amz-Signature=secret", "https://example.com/"},
		{"https://example.com/path?", "https://example.com/path"},
		{"https://example.com/Foo_(bar)", "https://example.com/Foo_(bar)"},
		{"https://example.com/%zz?X-Amz-Signature=secret", "<invalid URL>"},
		{"https://example.com/path\n?X-Amz-Signature=secret", "<invalid URL>"},
		{"https://user:pass@/path?secret", "<invalid URL>"},
		{"not a url?secret", "<invalid URL>"},
		{"https:opaque?secret", "<invalid URL>"},
	} {
		if got := safeDownloadURL(tc.in); got != tc.want {
			t.Errorf("safeDownloadURL(%q) = %q, want %q", tc.in, got, tc.want)
		}
	}
}

func TestDownloadNonHTTPSRefusalRedactsURL(t *testing.T) {
	bad := "http://user:supersecret@example.com/object?" + presignedQuery + "#supersecretfragment"
	_, _, err := Download(context.Background(), nil, bad, "", filepath.Join(t.TempDir(), "x"), 0o644, nil)
	assertNoURLSecrets(t, err)
	if !strings.Contains(err.Error(), "http://example.com/object") {
		t.Errorf("error should name the sanitized URL: %v", err)
	}
}

func TestDownloadStatusErrorsRedactURL(t *testing.T) {
	fastRetries(t)
	for _, status := range []int{http.StatusForbidden, http.StatusNotFound, http.StatusTooManyRequests, http.StatusInternalServerError} {
		t.Run(http.StatusText(status), func(t *testing.T) {
			srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				w.WriteHeader(status)
			}))
			defer srv.Close()

			_, _, err := Download(context.Background(), srv.Client(), presignedURL(srv.URL+"/object"), "", filepath.Join(t.TempDir(), "x"), 0o644, nil)
			assertNoURLSecrets(t, err)
			if !strings.Contains(err.Error(), srv.URL+"/object: ") {
				t.Errorf("error should name the sanitized URL and status: %v", err)
			}
		})
	}
}

func TestDownloadChecksumMismatchRedactsURL(t *testing.T) {
	fastRetries(t)
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Write([]byte("tampered"))
	}))
	defer srv.Close()

	_, _, err := Download(context.Background(), srv.Client(), presignedURL(srv.URL+"/object"), strings.Repeat("0", 64), filepath.Join(t.TempDir(), "x"), 0o644, nil)
	assertNoURLSecrets(t, err)
	if !strings.Contains(err.Error(), "sha256 mismatch for "+srv.URL+"/object:") {
		t.Errorf("error should name the sanitized URL: %v", err)
	}
}

func TestDownloadMalformedURLRedactsRawURL(t *testing.T) {
	fastRetries(t)
	for name, raw := range map[string]string{
		"bad escape":    "https://user:supersecret@example.com/%zz?" + presignedQuery,
		"control char":  "https://example.com/path\n?" + presignedQuery,
		"bad port":      "https://user:supersecret@example.com:badport/object?" + presignedQuery,
		"missing host":  "https://user:supersecret@/object?" + presignedQuery,
		"malformed url": "not a url?" + presignedQuery,
	} {
		t.Run(name, func(t *testing.T) {
			_, _, err := Download(context.Background(), http.DefaultClient, raw, "", filepath.Join(t.TempDir(), "x"), 0o644, nil)
			assertNoURLSecrets(t, err)
		})
	}
}

type failingTransport struct{ err error }

func (t failingTransport) RoundTrip(*http.Request) (*http.Response, error) { return nil, t.err }

func TestDownloadTransportErrorRedactsURL(t *testing.T) {
	fastRetries(t)
	raw := "https://user:supersecret@example.com/object?" + presignedQuery + "#supersecretfragment"
	client := &http.Client{Transport: failingTransport{err: errors.New("dial tcp: i/o timeout")}}
	_, _, err := Download(context.Background(), client, raw, "", filepath.Join(t.TempDir(), "x"), 0o644, nil)
	assertNoURLSecrets(t, err)
	var ue *url.Error
	if !errors.As(err, &ue) {
		t.Fatalf("expected *url.Error, got %T: %v", err, err)
	}
	if ue.URL != "https://example.com/object" {
		t.Errorf("url.Error.URL = %q", ue.URL)
	}

	nested := &http.Client{Transport: failingTransport{err: &url.Error{Op: "Get", URL: raw, Err: context.Canceled}}}
	_, _, err = Download(context.Background(), nested, raw, "", filepath.Join(t.TempDir(), "x"), 0o644, nil)
	assertNoURLSecrets(t, err)
	if !errors.Is(err, context.Canceled) {
		t.Errorf("errors.Is(err, context.Canceled) = false: %v", err)
	}
}

func TestDownloadCanceledErrorRedactsURL(t *testing.T) {
	fastRetries(t)
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	raw := "https://user:supersecret@example.com/object?" + presignedQuery
	_, _, err := Download(ctx, http.DefaultClient, raw, "", filepath.Join(t.TempDir(), "x"), 0o644, nil)
	assertNoURLSecrets(t, err)
	if !errors.Is(err, context.Canceled) {
		t.Errorf("errors.Is(err, context.Canceled) = false: %v", err)
	}
}

func TestDownloadRetriesTransientFailures(t *testing.T) {
	fastRetries(t)
	body := []byte("frankenphp binary")
	var calls atomic.Int32
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch calls.Add(1) {
		case 1:
			w.WriteHeader(http.StatusBadGateway)
		case 2: // truncated body: promise more bytes than we send, then drop the connection
			w.Header().Set("Content-Length", "1000")
			w.Write(body[:5])
			hj, _ := w.(http.Hijacker)
			conn, _, _ := hj.Hijack()
			conn.Close()
		default:
			w.Write(body)
		}
	}))
	defer srv.Close()

	sum := sha256.Sum256(body)
	dst := filepath.Join(t.TempDir(), "bin")
	if _, _, err := Download(context.Background(), srv.Client(), srv.URL+"/f", hex.EncodeToString(sum[:]), dst, 0o755, nil); err != nil {
		t.Fatal(err)
	}
	if got, _ := os.ReadFile(dst); string(got) != string(body) || calls.Load() != 3 {
		t.Fatalf("calls=%d body=%q", calls.Load(), got)
	}
}

func TestDownloadDoesNotRetryPermanentFailures(t *testing.T) {
	fastRetries(t)
	for name, handler := range map[string]http.HandlerFunc{
		"not found":         func(w http.ResponseWriter, r *http.Request) { http.NotFound(w, r) },
		"checksum mismatch": func(w http.ResponseWriter, r *http.Request) { w.Write([]byte("tampered")) },
	} {
		t.Run(name, func(t *testing.T) {
			var calls atomic.Int32
			srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { calls.Add(1); handler(w, r) }))
			defer srv.Close()
			dst := filepath.Join(t.TempDir(), "bin")
			_, _, err := Download(context.Background(), srv.Client(), srv.URL+"/f", strings.Repeat("0", 64), dst, 0o644, nil)
			if err == nil || calls.Load() != 1 {
				t.Fatalf("err=%v calls=%d", err, calls.Load())
			}
			if _, statErr := os.Stat(dst); !os.IsNotExist(statErr) {
				t.Fatal("nothing may be written on failure")
			}
		})
	}
}

func TestDownloadGivesUpAfterMaxAttemptsAndHonoursCancel(t *testing.T) {
	fastRetries(t)
	var calls atomic.Int32
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls.Add(1)
		w.WriteHeader(http.StatusServiceUnavailable)
	}))
	defer srv.Close()

	if _, _, err := Download(context.Background(), srv.Client(), srv.URL+"/f", "", filepath.Join(t.TempDir(), "x"), 0o644, nil); err == nil || calls.Load() != 4 {
		t.Fatalf("err=%v calls=%d", err, calls.Load())
	}

	DownloadBackoff = time.Hour
	ctx, cancel := context.WithTimeout(context.Background(), 50*time.Millisecond)
	defer cancel()
	start := time.Now()
	if _, _, err := Download(ctx, srv.Client(), srv.URL+"/f", "", filepath.Join(t.TempDir(), "y"), 0o644, nil); err == nil || time.Since(start) > 5*time.Second {
		t.Fatalf("cancel not honoured: err=%v after %s", err, time.Since(start))
	}
}
