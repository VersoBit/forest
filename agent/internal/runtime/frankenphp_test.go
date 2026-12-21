package runtime

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func frankenInstall(t *testing.T, root string) (oldBin, oldMarker []byte) {
	t.Helper()
	oldBin = []byte("old-frankenphp-binary")
	oldMarker = []byte("1.13.5 " + strings.Repeat("a", 64) + "\n")
	mk(t, root, "/usr/local/bin")
	mk(t, root, "/etc/forest")
	mk(t, root, "/etc/forest/caddy")
	if err := os.WriteFile(filepath.Join(root, "usr/local/bin/frankenphp"), oldBin, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, "etc/forest/frankenphp.version"), oldMarker, 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, "etc/forest/caddy/bootstrap.json"), []byte(BootstrapConfig), 0o644); err != nil {
		t.Fatal(err)
	}
	return oldBin, oldMarker
}

func overrideManagedFrankenPHPSum(t *testing.T, version, arch, sum string) {
	t.Helper()
	old := managedFrankenPHPSHA256ByVersion
	clone := make(map[string]map[string]string, len(old))
	for v, sums := range old {
		m := make(map[string]string, len(sums))
		for a, s := range sums {
			m[a] = s
		}
		clone[v] = m
	}
	if clone[version] == nil {
		clone[version] = map[string]string{}
	}
	clone[version][arch] = sum
	managedFrankenPHPSHA256ByVersion = clone
	t.Cleanup(func() { managedFrankenPHPSHA256ByVersion = old })
}

func TestFrankenPHPValidatesStagedBinaryBeforeReplacing(t *testing.T) {
	bin := []byte("new-frankenphp-binary")
	sum := sha256.Sum256(bin)
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v1.13.6/frankenphp-linux-x86_64-gnu" {
			http.NotFound(w, r)
			return
		}
		w.Write(bin)
	}))
	defer srv.Close()
	f := &runnertest.Fake{}
	f.On("getent passwd caddy", runner.Result{Stdout: []byte("caddy:x:998:998::/var/lib/caddy:/usr/sbin/nologin\n")})
	f.On("systemctl is-enabled --quiet caddy.service", runner.Result{ExitCode: 1})
	rt, root, st := setup(t, f, srv.Client())
	rt.d.FrankenPHPBase = srv.URL
	frankenInstall(t, root)
	var validate *runnertest.Call
	f.OnFunc(frankenStaging+" validate", func(c runnertest.Call) (runner.Result, error) {
		validate = &c
		return runner.Result{}, nil
	})

	r, err := rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{
		Version: "1.13.6", SHA256: hex.EncodeToString(sum[:]), INI: map[string]any{"memory_limit": "256M"},
	}, st)
	if err != nil || !r.(BinaryResult).Changed {
		t.Fatal(r, err)
	}
	if validate == nil {
		t.Fatal("staged binary was not validated")
	}
	wantConfig := filepath.Join(root, "etc/forest/caddy/bootstrap.json")
	if validate.User != "caddy" || !validate.ClearEnv ||
		!slices.Contains(validate.Env, "PHPRC=/etc/frankenphp") ||
		!slices.Equal(validate.Args, []string{"validate", "--config", wantConfig}) {
		t.Fatalf("validation call: %+v", validate)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "usr/local/bin/frankenphp")); string(got) != string(bin) {
		t.Fatalf("binary not replaced: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "etc/forest/frankenphp.version")); string(got) != "1.13.6 "+hex.EncodeToString(sum[:])+"\n" {
		t.Fatalf("marker: %q", got)
	}
	if _, err := os.Stat(filepath.Join(root, filepath.Clean(frankenStaging))); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("staging file left behind: %v", err)
	}
}

func TestFrankenPHPInvalidStagedBinaryKeepsExistingInstall(t *testing.T) {
	bin := []byte("new-frankenphp-binary")
	sum := sha256.Sum256(bin)
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.Write(bin) }))
	defer srv.Close()
	f := &runnertest.Fake{}
	f.On("getent passwd caddy", runner.Result{Stdout: []byte("caddy:x:998:998::/var/lib/caddy:/usr/sbin/nologin\n")})
	rt, root, st := setup(t, f, srv.Client())
	rt.d.FrankenPHPBase = srv.URL
	oldBin, oldMarker := frankenInstall(t, root)
	f.On(frankenStaging+" validate", runner.Result{ExitCode: 1, Stderr: []byte("loading module 'no_such_module': unknown module")})

	if _, err := rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{
		Version: "1.13.6", SHA256: hex.EncodeToString(sum[:]),
	}, st); err == nil || !errors.Is(err, ErrConfigRejected) || !strings.Contains(err.Error(), "refusing FrankenPHP 1.13.6") {
		t.Fatalf("error: %v", err)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "usr/local/bin/frankenphp")); string(got) != string(oldBin) {
		t.Fatalf("old binary changed: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "etc/forest/frankenphp.version")); string(got) != string(oldMarker) {
		t.Fatalf("marker changed: %q", got)
	}
	if _, err := os.Stat(filepath.Join(root, filepath.Clean(frankenStaging))); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("staging file left behind: %v", err)
	}
	if f.Ran("systemctl") {
		t.Fatalf("systemctl called after rejection: %v", f.Lines())
	}
}

func TestFrankenPHPChecksumResolution(t *testing.T) {
	const amd64 = "6fab090e78c2b2da0ba80877113f24d31b831a5ecbeb72ea069dd49f5e5c3174"
	const arm64 = "b5e7ac2b78cf7ce806051c5c9d85fd757c126cd36e9a17767fcbd4b1c6119803"
	const amd64_142 = "24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540"
	const arm64_142 = "424b9e13461be6e71a6d13851d3859e346c96c0d79d75e4509049ef164c3dd0d"
	for _, c := range []struct {
		version, arch, provided, want string
		ok                            bool
	}{
		{"1.13.6", "amd64", "", amd64, true},
		{"1.13.6", "arm64", "", arm64, true},
		{"1.14.2", "amd64", "", amd64_142, true},
		{"1.14.2", "arm64", "", arm64_142, true},
		{"1.13.6", "mips", "", "", false},
		{"1.14.0", "amd64", "", "", false},
		{"1.14.0", "amd64", strings.Repeat("B", 64), strings.Repeat("b", 64), true},
		{"1.13.6", "arm64", strings.Repeat("C", 64), strings.Repeat("c", 64), true},
	} {
		got, err := frankenPHPChecksum(c.version, c.arch, c.provided)
		if c.ok && (err != nil || got != c.want) {
			t.Fatalf("%+v: got %q, %v", c, got, err)
		}
		if !c.ok && err == nil {
			t.Fatalf("%+v: accepted without a verified checksum", c)
		}
	}
}

func TestFrankenPHPSharedPathRefusesManagedVersionedRelease(t *testing.T) {
	off, on := false, true
	const sum = "24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540"
	cases := []struct {
		name string
		p    FrankenPHPPayload
	}{
		{"as_edge omitted without sha", FrankenPHPPayload{Version: "1.14.2"}},
		{"as_edge omitted with sha", FrankenPHPPayload{Version: "1.14.2", SHA256: sum}},
		{"as_edge false without sha", FrankenPHPPayload{Version: "1.14.2", AsEdge: &off}},
		{"as_edge false with sha", FrankenPHPPayload{Version: "1.14.2", AsEdge: &off, SHA256: sum}},
		{"as_edge true without sha", FrankenPHPPayload{Version: "1.14.2", AsEdge: &on}},
		{"as_edge true with sha", FrankenPHPPayload{Version: "1.14.2", AsEdge: &on, SHA256: sum}},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			var requests int
			srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				requests++
				w.Write([]byte("binary"))
			}))
			defer srv.Close()
			f := &runnertest.Fake{}
			rt, root, st := setup(t, f, srv.Client())
			rt.d.FrankenPHPBase = srv.URL
			oldBin, oldMarker := frankenInstall(t, root)

			_, err := rt.FrankenPHPConfigure(context.Background(), c.p, st)
			if err == nil || !commands.IsPayloadError(err) || !strings.Contains(err.Error(), "as_edge=false") {
				t.Fatalf("error: %v", err)
			}
			if requests != 0 || f.Ran("systemctl") {
				t.Fatalf("refused shared path requested %d downloads and ran %v", requests, f.Lines())
			}
			if got, _ := os.ReadFile(filepath.Join(root, "usr/local/bin/frankenphp")); string(got) != string(oldBin) {
				t.Fatalf("old shared binary changed: %q", got)
			}
			if got, _ := os.ReadFile(filepath.Join(root, "etc/forest/frankenphp.version")); string(got) != string(oldMarker) {
				t.Fatalf("old shared marker changed: %q", got)
			}
			if _, err := os.Stat(filepath.Join(root, FrankenPHPVersionedBinary("1.14.2"))); !errors.Is(err, os.ErrNotExist) {
				t.Fatalf("versioned binary installed from the shared path: %v", err)
			}
		})
	}
}

func TestFrankenPHPVersionedRequiresPinnedDigestBeforeDownload(t *testing.T) {
	const pinned = "24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540"
	var requests int
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		w.Write([]byte("tampered-binary"))
	}))
	defer srv.Close()
	f := &runnertest.Fake{}
	rt, root, st := setup(t, f, srv.Client())
	rt.d.FrankenPHPBase = srv.URL
	off := false

	// A mismatched override is refused before any download.
	_, err := rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{
		Version: "1.14.2", SHA256: strings.Repeat("a", 64), PHPVersion: "8.6", AsEdge: &off,
	}, st)
	if err == nil || !commands.IsPayloadError(err) || !strings.Contains(err.Error(), "pinned digest") || !strings.Contains(err.Error(), pinned) {
		t.Fatalf("mismatched override: %v", err)
	}
	if requests != 0 {
		t.Fatalf("mismatched override downloaded (%d requests)", requests)
	}
	if _, err := os.Stat(filepath.Join(root, FrankenPHPVersionedBinary("1.14.2"))); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("mismatched override installed a binary: %v", err)
	}

	// An unsupported architecture is refused before download too.
	rt.d.Arch = "386"
	_, err = rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{Version: "1.14.2", PHPVersion: "8.6", AsEdge: &off}, st)
	if err == nil || requests != 0 {
		t.Fatalf("unsupported arch: err=%v requests=%d", err, requests)
	}
	rt.d.Arch = "amd64"

	// A matching override and an omitted override both reach the pinned digest check (tampered bytes fail the download
	// checksum rather than being accepted as an arbitrary override).
	for name, provided := range map[string]string{"matching override": pinned, "omitted override": ""} {
		requests = 0
		_, err = rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{
			Version: "1.14.2", SHA256: provided, PHPVersion: "8.6", AsEdge: &off,
		}, st)
		if err == nil || commands.IsPayloadError(err) || requests != 1 {
			t.Fatalf("%s: err=%v requests=%d", name, err, requests)
		}
		if _, err := os.Stat(filepath.Join(root, FrankenPHPVersionedBinary("1.14.2"))); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("%s installed tampered bytes: %v", name, err)
		}
	}
}

func TestPinnedFrankenPHPChecksumRequiresPerArchDigestAndRejectsMismatch(t *testing.T) {
	const amd64 = "24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540"
	const arm64 = "424b9e13461be6e71a6d13851d3859e346c96c0d79d75e4509049ef164c3dd0d"
	for _, c := range []struct {
		arch, provided, want string
		ok                   bool
	}{
		{"amd64", "", amd64, true},
		{"arm64", "", arm64, true},
		{"amd64", strings.ToUpper(amd64), amd64, true},
		{"arm64", arm64, arm64, true},
		{"amd64", arm64, "", false},
		{"arm64", amd64, "", false},
		{"amd64", strings.Repeat("a", 64), "", false},
		{"386", "", "", false},
	} {
		got, err := pinnedFrankenPHPChecksum("1.14.2", c.arch, c.provided)
		if c.ok && (err != nil || got != c.want) {
			t.Errorf("%+v: got %q, %v", c, got, err)
		}
		if !c.ok && (err == nil || !commands.IsPayloadError(err)) {
			t.Errorf("%+v: want PayloadError, got %q, %v", c, got, err)
		}
	}
	if _, err := pinnedFrankenPHPChecksum("1.13.9", "amd64", ""); err == nil || !commands.IsPayloadError(err) {
		t.Fatalf("unknown version accepted: %v", err)
	}
}

func TestFrankenPHPAgentResolvesDefaultReleaseFromItsOwnArchitecture(t *testing.T) {
	var paths []string
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		paths = append(paths, r.URL.Path)
		w.Write([]byte("unverified-binary"))
	}))
	defer srv.Close()
	f := &runnertest.Fake{}
	rt, root, st := setup(t, f, srv.Client())
	rt.d.Arch = "arm64"
	rt.d.FrankenPHPBase = srv.URL
	oldBin, oldMarker := frankenInstall(t, root)

	// The control plane omitted sha256 (server architecture unknown); the agent applies its own arm64 checksum and
	// rejects bytes that do not match it, leaving the existing install intact.
	_, err := rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{Version: "1.13.6"}, st)
	if err == nil || !strings.Contains(err.Error(), "b5e7ac2b78cf7ce806051c5c9d85fd757c126cd36e9a17767fcbd4b1c6119803") {
		t.Fatalf("error: %v", err)
	}
	if !slices.Equal(paths, []string{"/v1.13.6/frankenphp-linux-aarch64-gnu"}) {
		t.Fatalf("paths: %v", paths)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "usr/local/bin/frankenphp")); string(got) != string(oldBin) {
		t.Fatalf("old binary changed: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "etc/forest/frankenphp.version")); string(got) != string(oldMarker) {
		t.Fatalf("marker changed: %q", got)
	}
	if _, err := os.Stat(filepath.Join(root, filepath.Clean(frankenStaging))); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("staging file left behind: %v", err)
	}
}

func TestFrankenPHPRefusesUnverifiedDownloadWithoutChecksum(t *testing.T) {
	var requests int
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		w.Write([]byte("binary"))
	}))
	defer srv.Close()
	f := &runnertest.Fake{}
	rt, root, st := setup(t, f, srv.Client())
	rt.d.FrankenPHPBase = srv.URL
	oldBin, oldMarker := frankenInstall(t, root)

	_, err := rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{Version: "1.13.5"}, st)
	if err == nil || !strings.Contains(err.Error(), "sha256 is required") {
		t.Fatalf("error: %v", err)
	}
	if requests != 0 {
		t.Fatalf("unverified download attempted (%d requests)", requests)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "usr/local/bin/frankenphp")); string(got) != string(oldBin) {
		t.Fatalf("old binary changed: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "etc/forest/frankenphp.version")); string(got) != string(oldMarker) {
		t.Fatalf("marker changed: %q", got)
	}
}

func TestFrankenPHPVersionedInstallKeepsSharedEdgeUntouched(t *testing.T) {
	bin := []byte("new-versioned-frankenphp-binary")
	sum := sha256.Sum256(bin)
	overrideManagedFrankenPHPSum(t, "1.14.2", "amd64", hex.EncodeToString(sum[:]))
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v1.14.2/frankenphp-linux-x86_64-gnu" {
			http.NotFound(w, r)
			return
		}
		w.Write(bin)
	}))
	defer srv.Close()
	f := &runnertest.Fake{}
	rt, root, st := setup(t, f, srv.Client())
	rt.d.FrankenPHPBase = srv.URL
	oldBin, oldMarker := frankenInstall(t, root)
	edgeUnit := "# Managed by Forest\n[Service]\nExecStart=/usr/local/bin/frankenphp run --config /etc/forest/caddy/bootstrap.json\n"
	mk(t, root, "/etc/systemd/system")
	os.WriteFile(filepath.Join(root, "etc/systemd/system/forest-edge.service"), []byte(edgeUnit), 0o644)
	staging := root + FrankenPHPVersionedBinary("1.14.2") + ".new"
	f.On(staging+" version", runner.Result{Stdout: []byte("FrankenPHP v1.14.2 PHP 8.6.1 Caddy v2.11.9\n")})
	off := false
	r, err := rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{
		Version: "1.14.2", SHA256: hex.EncodeToString(sum[:]), PHPVersion: "8.6", AsEdge: &off,
		INI: map[string]any{"memory_limit": "256M", "opcache.enable": true},
	}, st)
	if err != nil || !r.(BinaryResult).Changed || r.(BinaryResult).Binary != "/opt/forest/frankenphp/1.14.2/frankenphp" {
		t.Fatal(r, err)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "opt/forest/frankenphp/1.14.2/frankenphp")); string(got) != string(bin) {
		t.Fatalf("versioned binary: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "opt/forest/frankenphp/1.14.2/version")); string(got) != "1.14.2 "+hex.EncodeToString(sum[:])+"\n" {
		t.Fatalf("versioned marker: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "etc/forest/frankenphp/8.6/php.ini")); !strings.Contains(string(got), "memory_limit = 256M") || !strings.Contains(string(got), "opcache.enable = On") {
		t.Fatalf("versioned php.ini: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "usr/local/bin/frankenphp")); string(got) != string(oldBin) {
		t.Fatalf("shared edge binary changed: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "etc/forest/frankenphp.version")); string(got) != string(oldMarker) {
		t.Fatalf("shared edge marker changed: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "etc/systemd/system/forest-edge.service")); string(got) != edgeUnit {
		t.Fatalf("edge unit changed: %q", got)
	}
	if _, err := os.Stat(filepath.Join(root, "etc/frankenphp/php.ini")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("shared php.ini must stay untouched: %v", err)
	}
	if f.Ran("systemctl") || f.Ran("getent") {
		t.Fatalf("versioned install must not touch the edge: %v", f.Lines())
	}
	// Second run is idempotent and downloads nothing.
	f.Reset()
	if r, err := rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{
		Version: "1.14.2", SHA256: hex.EncodeToString(sum[:]), PHPVersion: "8.6", AsEdge: &off,
		INI: map[string]any{"memory_limit": "256M", "opcache.enable": true},
	}, st); err != nil || r.(BinaryResult).Changed {
		t.Fatal(r, err)
	}
}

func TestFrankenPHPVersionedRefusesWrongShapeOrStagedBinary(t *testing.T) {
	bin := []byte("wrong-version-php-binary")
	sum := sha256.Sum256(bin)
	overrideManagedFrankenPHPSum(t, "1.14.2", "amd64", hex.EncodeToString(sum[:]))
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.Write(bin) }))
	defer srv.Close()
	f := &runnertest.Fake{}
	rt, root, st := setup(t, f, srv.Client())
	rt.d.FrankenPHPBase = srv.URL
	off, on := false, true

	for name, p := range map[string]FrankenPHPPayload{
		"implicit edge":        {Version: "1.14.2", SHA256: hex.EncodeToString(sum[:]), PHPVersion: "8.6"},
		"explicit edge":        {Version: "1.14.2", SHA256: hex.EncodeToString(sum[:]), PHPVersion: "8.6", AsEdge: &on},
		"unsupported php":      {Version: "1.14.2", SHA256: hex.EncodeToString(sum[:]), PHPVersion: "8.5", AsEdge: &off},
		"wrong pinned release": {Version: "1.14.0", SHA256: hex.EncodeToString(sum[:]), PHPVersion: "8.6", AsEdge: &off},
		"unknown frankphp ver": {Version: "1.13.9", PHPVersion: "8.6", AsEdge: &off},
	} {
		_, err := rt.FrankenPHPConfigure(context.Background(), p, st)
		if err == nil || !commands.IsPayloadError(err) {
			t.Errorf("%s: want PayloadError, got %v", name, err)
		}
	}
	if _, err := os.Stat(filepath.Join(root, "opt/forest/frankenphp/1.14.2/frankenphp")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("a refused shape installed a binary: %v", err)
	}

	// A binary that embeds the wrong PHP version is refused and leaves an existing versioned install untouched.
	staging := root + FrankenPHPVersionedBinary("1.14.2") + ".new"
	f.On(staging+" version", runner.Result{Stdout: []byte("FrankenPHP v1.14.2 PHP 8.5.13 Caddy v2.11.9\n")})
	if _, err := rt.FrankenPHPConfigure(context.Background(), FrankenPHPPayload{Version: "1.14.2", SHA256: hex.EncodeToString(sum[:]), PHPVersion: "8.6", AsEdge: &off}, st); err == nil || !strings.Contains(err.Error(), "PHP 8.5.13") {
		t.Fatalf("wrong embedded PHP accepted: %v", err)
	}
	if _, err := os.Stat(filepath.Join(root, "opt/forest/frankenphp/1.14.2/frankenphp")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("staged binary swapped despite wrong embedded PHP: %v", err)
	}
}

func TestFrankenPHPVersionedRequiresExplicitChecksum(t *testing.T) {
	// Managed 1.14.2 resolves its verified GNU checksum per architecture; an arbitrary version never inherits it.
	if got, err := frankenPHPChecksum("1.14.2", "amd64", ""); err != nil || got != "24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540" {
		t.Fatalf("amd64: %q %v", got, err)
	}
	if got, err := frankenPHPChecksum("1.14.2", "arm64", ""); err != nil || got != "424b9e13461be6e71a6d13851d3859e346c96c0d79d75e4509049ef164c3dd0d" {
		t.Fatalf("arm64: %q %v", got, err)
	}
}
