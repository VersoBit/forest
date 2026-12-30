package presign

import (
	"errors"
	"net/url"
	"strings"
	"testing"
)

func TestRedactNeverLeaksSignatureOnMalformedURLs(t *testing.T) {
	const secret = "SECRET"
	malformed := []string{
		"https://example.com/upload?X-Amz-Signature=" + secret + "%ZZ",
		"https://example.com/\x7f?X-Amz-Signature=" + secret,
		"https://example.com:bad?X-Amz-Signature=" + secret,
	}
	for _, raw := range malformed {
		t.Run(raw, func(t *testing.T) {
			uerr := &url.Error{Op: "put", URL: raw, Err: errors.New("boom")}
			got := Redact(uerr).Error()
			if strings.Contains(got, secret) || strings.Contains(got, raw) {
				t.Fatalf("Redact leaked URL: %q", got)
			}
		})
	}
	// When url.Parse fails, the raw URL is scrubbed from the wrapped error too.
	for _, raw := range []string{"https://example.com:bad?X-Amz-Signature=" + secret, "https://example.com/\x7f?X-Amz-Signature=" + secret} {
		uerr := &url.Error{Op: "put", URL: raw, Err: errors.New("PUT " + raw + ": boom")}
		got := Redact(uerr).Error()
		if strings.Contains(got, secret) || strings.Contains(got, raw) {
			t.Fatalf("Redact leaked raw URL in wrapped error: %q", got)
		}
	}
}

func TestRedactKeepsHostAndPathForValidURL(t *testing.T) {
	uerr := &url.Error{Op: "put", URL: "https://example.com/path/object?X-Amz-Signature=SECRET", Err: errors.New("connection reset")}
	got := Redact(uerr).Error()
	if strings.Contains(got, "SECRET") || !strings.Contains(got, "https://example.com/path/object") {
		t.Fatalf("Redact = %q", got)
	}
}

func TestStripQuery(t *testing.T) {
	if got := StripQuery("https://example.com/path/object?X-Amz-Signature=x"); got != "https://example.com/path/object" {
		t.Fatalf("StripQuery = %q", got)
	}
	if got := StripQuery("https://example.com:bad?X-Amz-Signature=x"); got != "" {
		t.Fatalf("StripQuery malformed = %q", got)
	}
}
