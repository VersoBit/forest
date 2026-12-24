package kopia

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/db"
	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/volumes"
)

type fakeRunner struct {
	mu    sync.Mutex
	calls []runner.Cmd
	fn    func(c runner.Cmd) (runner.Result, error)
}

func (f *fakeRunner) Run(_ context.Context, c runner.Cmd) (runner.Result, error) {
	// Drain stdin if caller didn't read it so io.Pipe writers never deadlock.
	f.mu.Lock()
	f.calls = append(f.calls, c)
	f.mu.Unlock()
	if f.fn != nil {
		return f.fn(c)
	}
	if c.Stdin != nil {
		_, _ = io.Copy(io.Discard, c.Stdin)
	}
	return runner.Result{ExitCode: 0}, nil
}

func shaHex(b []byte) string {
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

func makeTarGz(t *testing.T, name string, data []byte) []byte {
	t.Helper()
	var buf bytes.Buffer
	gw := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gw)
	if err := tw.WriteHeader(&tar.Header{Name: name, Mode: 0o755, Size: int64(len(data)), Typeflag: tar.TypeReg}); err != nil {
		t.Fatal(err)
	}
	if _, err := tw.Write(data); err != nil {
		t.Fatal(err)
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	if err := gw.Close(); err != nil {
		t.Fatal(err)
	}
	return buf.Bytes()
}

type testStream struct {
	out, err bytes.Buffer
}

func (s *testStream) Stdout() io.Writer   { return &s.out }
func (s *testStream) Stderr() io.Writer   { return &s.err }
func (s *testStream) Progress(float64)    {}
func (s *testStream) Emit(string, string) {}

func newTestRepo(url, sum, format string) RepoConfig {
	return RepoConfig{
		Endpoint:        "s3.us-east-1.amazonaws.com",
		Region:          "us-east-1",
		Bucket:          "forest-test-bucket",
		Prefix:          "kopia/org-1",
		AccessKeyID:     "AKIASECRETKEY123456",
		SecretAccessKey: "VERYSECRETACCESSVALUE",
		Password:        "very-secret-repo-password-12345",
		SourceHost:      "forest-org-01hzyorg00000000000000001",
		SourceUser:      "forest",
		Binary: BinarySpec{
			Version: "0.23.1",
			URL:     url,
			SHA256:  sum,
			Format:  format,
		},
	}
}

func TestBinaryInstallAndSHA256AndTarGzExtraction(t *testing.T) {
	root := t.TempDir()
	binData := []byte("#!/bin/sh\necho kopia-fake\n")
	tarBytes := makeTarGz(t, "kopia-0.23.1-linux-x64/kopia", binData)
	tarSum := shaHex(tarBytes)

	var requests int
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		switch r.URL.Path {
		case "/kopia.tar.gz":
			_, _ = w.Write(tarBytes)
		case "/kopia-bin":
			_, _ = w.Write(binData)
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	svc := New(Deps{
		Runner:   &fakeRunner{},
		FS:       hostfs.FS{Root: root},
		HTTP:     srv.Client(),
		RunDir:   "/run/forest",
		StateDir: "/var/lib/forest",
	})
	st := &testStream{}

	// Wrong checksum must fail cleanly.
	badSpec := BinarySpec{Version: "0.23.1", URL: srv.URL + "/kopia.tar.gz", SHA256: strings.Repeat("0", 64), Format: "tar.gz"}
	if _, err := svc.ensureBinary(context.Background(), badSpec, st); err == nil {
		t.Fatal("expected sha256 mismatch error")
	}

	// Valid tar.gz extracts binary cleanly and sets 0755.
	goodTar := BinarySpec{Version: "0.23.1", URL: srv.URL + "/kopia.tar.gz", SHA256: tarSum, Format: "tar.gz"}
	gotPath, err := svc.ensureBinary(context.Background(), goodTar, st)
	if err != nil {
		t.Fatalf("ensureBinary tar.gz: %v", err)
	}
	gotBytes, err := os.ReadFile(gotPath)
	if err != nil || !bytes.Equal(gotBytes, binData) {
		t.Fatalf("extracted binary mismatch: err=%v got=%q", err, gotBytes)
	}

	// Repeated tar.gz call must hit the 3-field marker cache with zero HTTP requests.
	before := requests
	gotPathCached, err := svc.ensureBinary(context.Background(), goodTar, st)
	if err != nil || gotPathCached != gotPath || requests != before {
		t.Fatalf("expected cached tar.gz hit with zero HTTP requests: err=%v requests=%d->%d", err, before, requests)
	}

	// Valid raw binary replaces cleanly and caches via marker.
	binSum := shaHex(binData)
	goodBin := BinarySpec{Version: "0.23.1", URL: srv.URL + "/kopia-bin", SHA256: binSum, Format: "binary"}
	gotPath2, err := svc.ensureBinary(context.Background(), goodBin, st)
	if err != nil || gotPath2 != gotPath {
		t.Fatalf("ensureBinary binary: %v", err)
	}
}

func TestSecretsNeverPassedAsArgsAndMaskedInErrors(t *testing.T) {
	root := t.TempDir()
	binPath := filepath.Join(root, "usr/local/bin/kopia")
	if err := os.MkdirAll(filepath.Dir(binPath), 0o755); err != nil {
		t.Fatal(err)
	}
	binData := []byte("kopia-bin")
	if err := os.WriteFile(binPath, binData, 0o755); err != nil {
		t.Fatal(err)
	}
	binSum := shaHex(binData)
	markerPath := filepath.Join(root, "etc/forest/kopia.version")
	_ = os.MkdirAll(filepath.Dir(markerPath), 0o755)
	_ = os.WriteFile(markerPath, []byte("0.23.1 "+binSum+"\n"), 0o644)

	repo := newTestRepo("https://cp.example.com/install/kopia/kopia-linux-amd64", binSum, "binary")
	fr := &fakeRunner{
		fn: func(c runner.Cmd) (runner.Result, error) {
			if c.Stderr != nil {
				_, _ = c.Stderr.Write([]byte("failed with " + repo.SecretAccessKey + " and " + repo.Password + " and " + repo.AccessKeyID))
			}
			return runner.Result{ExitCode: 1}, nil
		},
	}
	svc := New(Deps{Runner: fr, FS: hostfs.FS{Root: root}, RunDir: "/run/forest", StateDir: "/var/lib/forest"})
	_, _, err := svc.openSession(context.Background(), repo, &testStream{})
	if err == nil {
		t.Fatal("expected connect error")
	}
	for _, secret := range repo.Secrets() {
		if strings.Contains(err.Error(), secret) {
			t.Fatalf("error leaked secret %q: %s", secret, err)
		}
		if slices.Contains(fr.calls[0].Args, secret) {
			t.Fatalf("secret %q leaked into argv: %v", secret, fr.calls[0].Args)
		}
	}
	if !slices.Contains(fr.calls[0].Env, "AWS_ACCESS_KEY_ID="+repo.AccessKeyID) ||
		!slices.Contains(fr.calls[0].Env, "AWS_SECRET_ACCESS_KEY="+repo.SecretAccessKey) ||
		!slices.Contains(fr.calls[0].Env, "KOPIA_PASSWORD="+repo.Password) {
		t.Fatalf("expected secrets in env, got %v", fr.calls[0].Env)
	}
	// Session directory must be removed on failure.
	entries, _ := os.ReadDir(filepath.Join(root, "run/forest/kopia"))
	if len(entries) != 0 {
		t.Fatalf("expected ephemeral session dir cleaned up, left %d", len(entries))
	}
}

func TestCleanRelPathAndSymlinkSafeCopyIntoRoot(t *testing.T) {
	for _, bad := range []string{"", "/", "/etc/passwd", "../secret", "a/../b", "a/./b", "a//b", "a\\b", "a\x00b"} {
		if _, err := cleanRelPath(bad); err == nil {
			t.Errorf("expected %q to be rejected", bad)
		}
	}
	if got, err := cleanRelPath("uploads/2026/logo.png"); err != nil || got != "uploads/2026/logo.png" {
		t.Fatalf("got %q err=%v", got, err)
	}

	// Copy into os.Root must refuse symlink parent traversal and honor overwrite=false.
	live := t.TempDir()
	outside := t.TempDir()
	if err := os.Symlink(outside, filepath.Join(live, "escape")); err != nil {
		t.Fatal(err)
	}
	dstRoot, err := os.OpenRoot(live)
	if err != nil {
		t.Fatal(err)
	}
	defer dstRoot.Close()

	src := filepath.Join(t.TempDir(), "payload.txt")
	if err := os.WriteFile(src, []byte("hello"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, _, err := copyIntoRoot(dstRoot, src, "escape/pwned.txt", true); err == nil {
		t.Fatal("expected symlink parent traversal to fail")
	}
	if _, err := os.Stat(filepath.Join(outside, "pwned.txt")); err == nil {
		t.Fatal("wrote outside volume root!")
	}
	if _, _, err := copyIntoRoot(dstRoot, src, "ok/payload.txt", false); err != nil {
		t.Fatalf("expected safe copy to succeed: %v", err)
	}
	if _, _, err := copyIntoRoot(dstRoot, src, "ok/payload.txt", false); err == nil {
		t.Fatal("expected overwrite=false to refuse existing file")
	}
	if _, _, err := copyIntoRoot(dstRoot, src, "ok/payload.txt", true); err != nil {
		t.Fatalf("expected overwrite=true to succeed: %v", err)
	}
}

func TestDBBackupUncompressedFallbackOnOlderImage(t *testing.T) {
	root := t.TempDir()
	binPath := filepath.Join(root, "usr/local/bin/kopia")
	_ = os.MkdirAll(filepath.Dir(binPath), 0o755)
	binData := []byte("kopia-bin")
	_ = os.WriteFile(binPath, binData, 0o755)
	binSum := shaHex(binData)
	_ = os.MkdirAll(filepath.Join(root, "etc/forest"), 0o755)
	_ = os.WriteFile(filepath.Join(root, "etc/forest/kopia.version"), []byte("0.23.1 "+binSum+"\n"), 0o644)

	var dockerCalls [][]string
	fr := &fakeRunner{
		fn: func(c runner.Cmd) (runner.Result, error) {
			if c.Name == "docker" {
				dockerCalls = append(dockerCalls, c.Args)
				if slices.Contains(c.Args, "--uncompressed") {
					_, _ = c.Stderr.Write([]byte("flag provided but not defined: -uncompressed\n"))
					return runner.Result{ExitCode: 2}, nil
				}
				_, _ = c.Stdout.Write([]byte("PGDMP-fallback"))
				_, _ = c.Stderr.Write([]byte(`forest-db-result: {"format":"pg_dump-custom","bytes":14}` + "\n"))
				return runner.Result{ExitCode: 0}, nil
			}
			// kopia snapshot create
			if c.Stdin != nil {
				_, _ = io.Copy(io.Discard, c.Stdin)
			}
			if slices.Contains(c.Args, "snapshot") {
				_, _ = c.Stdout.Write([]byte(`{"id":"snap123","source":{"host":"forest-org-01hzyorg00000000000000001","userName":"forest","path":"/forest/db/01hzyinst00000000000000001/shop"},"rootEntry":{"obj":"kroot123","summ":{"size":14,"files":1,"dirs":1}}}`))
			}
			return runner.Result{ExitCode: 0}, nil
		},
	}
	dbs := db.New(db.Deps{Runner: fr, FS: hostfs.FS{Root: root}})
	vols := volumes.New(volumes.Deps{Runner: fr, FS: hostfs.FS{Root: root}})
	svc := New(Deps{
		Runner: fr, FS: hostfs.FS{Root: root}, DB: dbs, Volumes: vols,
		RunDir: "/run/forest", StateDir: "/var/lib/forest",
		ConnectOverride: func(context.Context, *session, commands.Stream) error { return nil },
	})
	repo := newTestRepo("https://cp.example.com/install/kopia/kopia-linux-amd64", binSum, "binary")
	resAny, err := svc.DBBackup(context.Background(), DBBackupPayload{
		Instance:   "01hzyinst00000000000000001",
		Engine:     "postgres",
		Database:   "shop",
		Kopia:      repo,
		SourcePath: "/forest/db/01hzyinst00000000000000001/shop",
	}, &testStream{})
	if err != nil {
		t.Fatalf("DBBackup fallback failed: %v", err)
	}
	res := resAny.(DBBackupResult)
	if len(dockerCalls) != 2 || !slices.Contains(dockerCalls[0], "--uncompressed") || slices.Contains(dockerCalls[1], "--uncompressed") {
		t.Fatalf("expected --uncompressed attempt then fallback retry, got %v", dockerCalls)
	}
	if res.SnapshotID != "snap123" || res.RootID != "kroot123" || res.PlaintextSHA256 != shaHex([]byte("PGDMP-fallback")) {
		t.Fatalf("unexpected result %+v", res)
	}
}
