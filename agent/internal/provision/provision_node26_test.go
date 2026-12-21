package provision

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"crypto/sha512"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

type tarEntry struct {
	name string
	body string
}

func testTarGz(entries []tarEntry) []byte {
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	for _, e := range entries {
		h := &tar.Header{Name: e.name, Typeflag: tar.TypeReg, Mode: 0o755, Size: int64(len(e.body))}
		_ = tw.WriteHeader(h)
		_, _ = tw.Write([]byte(e.body))
	}
	_ = tw.Close()
	_ = gz.Close()
	return buf.Bytes()
}

func sum256(b []byte) string {
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

func sri512(b []byte) string {
	s := sha512.Sum512(b)
	return "sha512-" + base64.StdEncoding.EncodeToString(s[:])
}

func TestNode26PlanPassesChecksumsToolchainAndMirror(t *testing.T) {
	node := testTarGz([]tarEntry{{"node-v26.15.1-linux-x64/bin/node", "ELF26"}})
	npm := testTarGz([]tarEntry{{"package/bin/npm-cli.js", "npm"}, {"package/bin/npx-cli.js", "npx"}})
	corepack := testTarGz([]tarEntry{
		{"package/dist/corepack.js", "cp"},
		{"package/dist/pnpm.js", "pnpm"},
		{"package/dist/yarn.js", "yarn"},
	})
	var paths []string
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		paths = append(paths, r.URL.Path)
		switch r.URL.Path {
		case "/nodejs/v26.15.1/node-v26.15.1-linux-x64.tar.gz":
			w.Write(node)
		case "/registry/npm/-/npm-12.2.3.tgz":
			w.Write(npm)
		case "/registry/corepack/-/corepack-0.37.0.tgz":
			w.Write(corepack)
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	document, _ := json.Marshal(map[string]any{
		"runtimes": map[string]any{
			"node": map[string]any{
				"versions": []string{"26.15.1"},
				"default":  "26.15.1",
				"mirror":   srv.URL + "/nodejs",
				"sha256": map[string]any{
					"26.15.1": map[string]string{"amd64": sum256(node), "arm64": strings.Repeat("f", 64)},
				},
				"toolchains": map[string]any{
					"26.15.1": map[string]string{
						"npm_version":        "12.2.3",
						"npm_sha256":         sum256(npm),
						"npm_integrity":      sri512(npm),
						"npm_mirror":         srv.URL + "/registry",
						"corepack_version":   "0.37.0",
						"corepack_sha256":    sum256(corepack),
						"corepack_integrity": sri512(corepack),
						"corepack_mirror":    srv.URL + "/registry",
					},
				},
			},
		},
	})
	plan, err := commands.Decode[Plan](json.RawMessage(document))
	if err != nil {
		t.Fatal(err)
	}

	root := t.TempDir()
	f := &runnertest.Fake{}
	h := newHost(f, root)
	p := New(Deps{Runner: f, FS: hostfs.FS{Root: root}, HTTP: srv.Client(), Arch: "amd64"})
	r, err := p.Apply(context.Background(), plan, commands.NewTestStream("c", &commands.Collector{}))
	if err != nil || !r.(Result).Changed {
		t.Fatalf("%+v %v", r, err)
	}
	wantPaths := []string{
		"/nodejs/v26.15.1/node-v26.15.1-linux-x64.tar.gz",
		"/registry/npm/-/npm-12.2.3.tgz",
		"/registry/corepack/-/corepack-0.37.0.tgz",
	}
	if strings.Join(paths, " ") != strings.Join(wantPaths, " ") {
		t.Fatalf("paths = %v, want %v", paths, wantPaths)
	}
	if !h.pkgs["libatomic1"] {
		t.Fatalf("libatomic1 not installed: %v", h.pkgs)
	}
	for rel, want := range map[string]string{
		"opt/forest/node/26.15.1/bin/node":                                "ELF26",
		"opt/forest/toolchains/node/26.15.1/npm/12.2.3/bin/npm-cli.js":    "npm",
		"opt/forest/toolchains/node/26.15.1/corepack/0.37.0/dist/pnpm.js": "pnpm",
	} {
		b, err := os.ReadFile(filepath.Join(root, rel))
		if err != nil || string(b) != want {
			t.Fatalf("%s = %q (%v)", rel, b, err)
		}
	}
	// default=true (the stack's Node is 26) links the global executables to the isolated toolchain.
	if l, _ := os.Readlink(filepath.Join(root, "usr/local/bin/npm")); l != "/opt/forest/toolchains/node/26.15.1/bin/npm" {
		t.Fatalf("/usr/local/bin/npm -> %q", l)
	}

	// Second apply is idempotent and downloads nothing.
	f.Reset()
	before := len(paths)
	r, err = p.Apply(context.Background(), plan, commands.NewTestStream("c", &commands.Collector{}))
	if err != nil || r.(Result).Changed || len(paths) != before {
		t.Fatalf("not idempotent: %+v %v paths=%v", r, err, paths)
	}
}

func TestNode26WithoutToolchainFailsExplicitly(t *testing.T) {
	root := t.TempDir()
	f := &runnertest.Fake{}
	newHost(f, root)
	plan, err := commands.Decode[Plan](json.RawMessage(`{"runtimes":{"node":{"versions":["26.15.1"],"default":"26.15.1"}}}`))
	if err != nil {
		t.Fatal(err)
	}
	p := New(Deps{Runner: f, FS: hostfs.FS{Root: root}, Arch: "amd64"})
	r, err := p.Apply(context.Background(), plan, commands.NewTestStream("c", &commands.Collector{}))
	if err == nil || !strings.Contains(err.Error(), "node:26.15.1") {
		t.Fatalf("err = %v", err)
	}
	res := r.(Result)
	if len(res.Steps) != 1 || !strings.Contains(res.Steps[0].Error, "requires an isolated npm/Corepack toolchain") {
		t.Fatalf("steps = %+v", res.Steps)
	}
}
