package db

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func TestRestoreKeyValueRestartsWithLiveContext(t *testing.T) {
	h := newHarness(t)
	ctx, cancel := context.WithCancel(context.Background())
	p := createPayload()
	p.Instance.Engine, p.Instance.Version, p.Instance.Image, p.Instance.TLS = "redis", "8", "ghcr.io/versobit/forest-redis:8", nil
	if _, err := h.db.InstanceCreate(ctx, p, stream()); err != nil {
		t.Fatal(err)
	}
	h.dock.startErr = func(ctx context.Context) error {
		if err := ctx.Err(); err != nil {
			return fmt.Errorf("ContainerStart received cancelled context: %w", err)
		}
		return nil
	}
	h.run.OnFunc("docker run", func(runnertest.Call) (runner.Result, error) {
		cancel() // simulate the dump reader cancelling the restore context on a read error
		return runner.Result{ExitCode: 4, Stderr: []byte("forest-db: conflict")}, nil
	})
	file, sha := sealedFile(t, h, "REDIS0012...")
	_, err := h.db.Restore(ctx, RestorePayload{Instance: instID, Engine: "redis", Database: "cache", Encryption: testEnc,
		Source: Location{Kind: "local", Path: file}, SHA256: sha}, stream())
	if err == nil || !strings.Contains(err.Error(), "conflict") {
		t.Fatalf("Restore error = %v, want failed restore", err)
	}
	if !h.dock.containers["forest-db-"+instID].State.Running {
		t.Fatal("instance left stopped after cancelled restore context")
	}
}

func TestRestoreKeyValuePreservesStartAndStreamErrors(t *testing.T) {
	h := newHarness(t)
	p := createPayload()
	p.Instance.Engine, p.Instance.Version, p.Instance.Image, p.Instance.TLS = "redis", "8", "ghcr.io/versobit/forest-redis:8", nil
	if _, err := h.db.InstanceCreate(context.Background(), p, stream()); err != nil {
		t.Fatal(err)
	}
	h.dock.startErr = func(context.Context) error { return errors.New("port 6379 already allocated") }
	h.run.On("docker run", runner.Result{ExitCode: 4, Stderr: []byte("forest-db: conflict")})

	err := h.db.restoreKeyValue(context.Background(), "forest-db-"+instID, strings.NewReader("x"), stream())
	if err == nil {
		t.Fatal("restoreKeyValue succeeded")
	}
	for _, want := range []string{"conflict", "starting", "port 6379"} {
		if !strings.Contains(err.Error(), want) {
			t.Fatalf("restoreKeyValue error %q missing %q", err, want)
		}
	}
	in := &dumpReader{err: errors.New("backup stream broke")}
	checked := in.check(err)
	for _, want := range []string{"backup stream broke", "conflict", "port 6379"} {
		if checked == nil || !strings.Contains(checked.Error(), want) {
			t.Fatalf("in.check error %v missing %q", checked, want)
		}
	}
}

func TestPresignedURLRedactNeverLeaksSignatureOnMalformedURLs(t *testing.T) {
	const secret = "SECRET"
	malformed := []string{
		"https://example.com/upload?X-Amz-Signature=" + secret + "%ZZ",
		"https://example.com/\x7f?X-Amz-Signature=" + secret,
		"https://example.com:bad?X-Amz-Signature=" + secret,
	}
	h := newHarness(t)
	file := filepath.Join(t.TempDir(), "data")
	if err := os.WriteFile(file, []byte("x"), 0o600); err != nil {
		t.Fatal(err)
	}
	for _, raw := range malformed {
		t.Run(fmt.Sprintf("%q", raw), func(t *testing.T) {
			err := h.db.put(context.Background(), file, 1, Location{Kind: "presigned_url", URL: raw})
			if err == nil {
				t.Fatalf("put accepted malformed URL %q", raw)
			}
			if strings.Contains(err.Error(), secret) {
				t.Fatalf("put error leaked signature: %v", err)
			}

			uerr := &url.Error{Op: "put", URL: raw, Err: errors.New("boom")}
			if redacted := redact(uerr); strings.Contains(redacted.Error(), secret) {
				t.Fatalf("redact leaked signature: %v", redacted)
			}
		})
	}
}

type hookStream struct {
	buf    strings.Builder
	onLine func(string)
}

func (s *hookStream) Stdout() io.Writer   { return hookWriter{s} }
func (s *hookStream) Stderr() io.Writer   { return io.Discard }
func (s *hookStream) Progress(float64)    {}
func (s *hookStream) Emit(string, string) {}

type hookWriter struct{ s *hookStream }

func (w hookWriter) Write(p []byte) (int, error) {
	w.s.buf.Write(p)
	if w.s.onLine != nil {
		w.s.onLine(string(p))
	}
	return len(p), nil
}

type exitZeroRunner struct {
	base   runner.Runner
	called bool
}

func (r *exitZeroRunner) Run(ctx context.Context, c runner.Cmd) (runner.Result, error) {
	if c.Stdin != nil {
		r.called = true
		_, _ = io.ReadAll(c.Stdin)
		return runner.Result{ExitCode: 0}, nil
	}
	return r.base.Run(ctx, c)
}

func TestRestoreSQLChecksStreamErrorEvenWhenExecSucceeds(t *testing.T) {
	h := newHarness(t)
	file, _ := sealedFile(t, h, "SELECT 1;\n-- trailing payload to corrupt\n")
	realFile := h.path(file)
	raw, err := os.ReadFile(realFile)
	if err != nil {
		t.Fatal(err)
	}
	corrupted := false
	st := &hookStream{onLine: func(line string) {
		if !corrupted && strings.Contains(line, "backup verified") {
			corrupted = true
			// Corrupt the authenticated ciphertext after verifyDump passes, simulating a TOCTOU / disk error.
			tampered := append([]byte(nil), raw...)
			tampered[len(tampered)-1] ^= 0xff
			_ = os.WriteFile(realFile, tampered, 0o600)
		}
	}}
	// Simulate forest-db draining stdin and exiting 0 before cancel propagates.
	zr := &exitZeroRunner{base: h.run}
	h.db.d.Runner = zr
	_, err = h.db.restoreInto(context.Background(), "forest-db-"+instID, "mysql", "shop", "", false, realFile, testEnc, "", st)
	if !corrupted {
		t.Fatalf("test did not corrupt file after verifyDump (restoreInto err = %v)", err)
	}
	if !zr.called {
		t.Fatalf("restoreSQL did not execute docker exec (restoreInto err = %v)", err)
	}
	if err == nil {
		t.Fatal("restoreInto returned nil despite dumpReader authentication error")
	}
}

func TestRedactKeepsHostAndPathForValidURL(t *testing.T) {
	uerr := &url.Error{Op: "put", URL: "https://example.com/path/object?X-Amz-Signature=SECRET", Err: errors.New("connection reset")}
	got := redact(uerr).Error()
	if strings.Contains(got, "SECRET") || !strings.Contains(got, "https://example.com/path/object") {
		t.Fatalf("redact = %q", got)
	}
}
