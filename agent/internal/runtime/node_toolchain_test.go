package runtime

import (
	"archive/tar"
	"context"
	"crypto/sha256"
	"crypto/sha512"
	"encoding/base64"
	"encoding/hex"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func tgzSum(b []byte) string {
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

func tgzSRI(b []byte) string {
	s := sha512.Sum512(b)
	return "sha512-" + base64.StdEncoding.EncodeToString(s[:])
}

func libatomicFake() *runnertest.Fake {
	f := &runnertest.Fake{}
	installed := false
	f.OnFunc("dpkg-query", func(c runnertest.Call) (runner.Result, error) {
		var b strings.Builder
		if installed && strings.Contains(strings.Join(c.Args, " "), "libatomic1") {
			b.WriteString("libatomic1\tinstalled\t1\n")
		}
		return runner.Result{Stdout: []byte(b.String()), ExitCode: map[bool]int{true: 0, false: 1}[installed]}, nil
	})
	f.OnFunc("apt-get update", func(runnertest.Call) (runner.Result, error) { return runner.Result{}, nil })
	f.OnFunc("apt-get install", func(c runnertest.Call) (runner.Result, error) {
		if strings.Contains(strings.Join(c.Args, " "), "libatomic1") {
			installed = true
		}
		return runner.Result{}, nil
	})
	return f
}

func node26Archives(t *testing.T) (node, npm, corepack []byte) {
	t.Helper()
	node = tgz([]entry{
		{name: "node-v26.15.1-linux-x64/", typ: tar.TypeDir},
		{name: "node-v26.15.1-linux-x64/bin/node", typ: tar.TypeReg, body: "ELF26"},
	})
	npm = tgz([]entry{
		{name: "package/bin/npm-cli.js", typ: tar.TypeReg, body: "npm12"},
		{name: "package/bin/npx-cli.js", typ: tar.TypeReg, body: "npx12"},
	})
	corepack = tgz([]entry{
		{name: "package/dist/corepack.js", typ: tar.TypeReg, body: "cp"},
		{name: "package/dist/pnpm.js", typ: tar.TypeReg, body: "pnpm"},
		{name: "package/dist/pnpx.js", typ: tar.TypeReg, body: "pnpx"},
		{name: "package/dist/yarn.js", typ: tar.TypeReg, body: "yarn"},
		{name: "package/dist/yarnpkg.js", typ: tar.TypeReg, body: "yarnpkg"},
	})
	return node, npm, corepack
}

func node26Server(t *testing.T, node, npm, corepack []byte, hits *int) *httptest.Server {
	t.Helper()
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if hits != nil {
			*hits++
		}
		switch r.URL.Path {
		case "/mirrors/node/v26.15.1/node-v26.15.1-linux-x64.tar.gz":
			w.Write(node)
		case "/registry/npm/-/npm-12.2.3.tgz":
			w.Write(npm)
		case "/registry/corepack/-/corepack-0.37.0.tgz":
			w.Write(corepack)
		default:
			http.NotFound(w, r)
		}
	}))
	t.Cleanup(srv.Close)
	return srv
}

func node26Payload(srv *httptest.Server, node, npm, corepack []byte) NodePayload {
	return NodePayload{
		Version:           "26.15.1",
		SHA256:            tgzSum(node),
		Mirror:            srv.URL + "/mirrors/node",
		NpmVersion:        "12.2.3",
		NpmSHA256:         tgzSum(npm),
		NpmIntegrity:      tgzSRI(npm),
		NpmMirror:         srv.URL + "/registry",
		CorepackVersion:   "0.37.0",
		CorepackSHA256:    tgzSum(corepack),
		CorepackIntegrity: tgzSRI(corepack),
		CorepackMirror:    srv.URL + "/registry",
	}
}

func TestNode26InstallIsolatedToolchain(t *testing.T) {
	node, npm, corepack := node26Archives(t)
	hits := 0
	srv := node26Server(t, node, npm, corepack, &hits)
	f := libatomicFake()
	rt, root, st := setup(t, f, srv.Client())
	payload := node26Payload(srv, node, npm, corepack)

	r, err := rt.NodeInstall(context.Background(), payload, st)
	if err != nil || !r.(NodeResult).Changed {
		t.Fatal(r, err)
	}
	read := func(rel string) string {
		b, err := os.ReadFile(filepath.Join(root, rel))
		if err != nil {
			t.Fatal(rel, err)
		}
		return string(b)
	}
	if read("opt/forest/node/26.15.1/bin/node") != "ELF26" {
		t.Fatal("node not extracted")
	}
	if read("opt/forest/toolchains/node/26.15.1/npm/12.2.3/bin/npm-cli.js") != "npm12" ||
		read("opt/forest/toolchains/node/26.15.1/npm/12.2.3/bin/npx-cli.js") != "npx12" ||
		read("opt/forest/toolchains/node/26.15.1/corepack/0.37.0/dist/pnpm.js") != "pnpm" ||
		read("opt/forest/toolchains/node/26.15.1/corepack/0.37.0/dist/yarn.js") != "yarn" {
		t.Fatal("toolchain packages not extracted")
	}
	if l, err := os.Readlink(filepath.Join(root, "opt/forest/toolchains/node/26.15.1/bin/node")); err != nil || l != "/opt/forest/node/26.15.1/bin/node" {
		t.Fatal("node wrapper", l, err)
	}
	npmWrapper := read("opt/forest/toolchains/node/26.15.1/bin/npm")
	wantNpm := `exec "/opt/forest/node/26.15.1/bin/node" "/opt/forest/toolchains/node/26.15.1/npm/12.2.3/bin/npm-cli.js" "$@"`
	if !strings.Contains(npmWrapper, wantNpm) {
		t.Fatalf("npm wrapper = %q", npmWrapper)
	}
	if !strings.Contains(read("opt/forest/toolchains/node/26.15.1/bin/npx"), "npx-cli.js") ||
		!strings.Contains(read("opt/forest/toolchains/node/26.15.1/bin/pnpm"), "corepack/0.37.0/dist/pnpm.js") ||
		!strings.Contains(read("opt/forest/toolchains/node/26.15.1/bin/yarn"), "corepack/0.37.0/dist/yarn.js") ||
		!strings.Contains(read("opt/forest/toolchains/node/26.15.1/bin/corepack"), "corepack/0.37.0/dist/corepack.js") {
		t.Fatal("toolchain wrappers missing targets")
	}
	if fi, err := os.Stat(filepath.Join(root, "opt/forest/toolchains/node/26.15.1/bin/npm")); err != nil || fi.Mode().Perm() != 0o755 {
		t.Fatal("wrapper mode", fi, err)
	}
	// default=false never changes /usr/local/bin.
	for _, b := range []string{"node", "npm", "npx", "corepack"} {
		if _, err := os.Lstat(filepath.Join(root, "usr/local/bin", b)); !os.IsNotExist(err) {
			t.Fatalf("/usr/local/bin/%s must not exist for a per-site install", b)
		}
	}
	if !f.Ran("apt-get install") || !f.Ran("apt-get update") {
		t.Fatal("libatomic1 not installed", f.Lines())
	}
	if hits != 3 {
		t.Fatalf("download hits = %d: %v", hits, f.Lines())
	}

	// Idempotent: nothing downloaded or rewritten.
	beforeHits := hits
	r, err = rt.NodeInstall(context.Background(), payload, st)
	if err != nil || r.(NodeResult).Changed || hits != beforeHits {
		t.Fatalf("not idempotent: %+v %v hits=%d/%d", r, err, hits, beforeHits)
	}

	// A server default (26 selected for the whole stack) links /usr/local/bin to the isolated toolchain.
	defaultPayload := payload
	defaultPayload.Default = true
	r, err = rt.NodeInstall(context.Background(), defaultPayload, st)
	if err != nil || !r.(NodeResult).Changed {
		t.Fatal(r, err)
	}
	for b, want := range map[string]string{
		"node":     "/opt/forest/toolchains/node/26.15.1/bin/node",
		"npm":      "/opt/forest/toolchains/node/26.15.1/bin/npm",
		"npx":      "/opt/forest/toolchains/node/26.15.1/bin/npx",
		"corepack": "/opt/forest/toolchains/node/26.15.1/bin/corepack",
	} {
		if l, err := os.Readlink(filepath.Join(root, "usr/local/bin", b)); err != nil || l != want {
			t.Fatalf("/usr/local/bin/%s -> %q (%v), want %q", b, l, err, want)
		}
	}
	if r, _ := rt.NodeInstall(context.Background(), defaultPayload, st); r.(NodeResult).Changed {
		t.Fatal("default symlinks not idempotent")
	}
}

func TestNode26RequiresPinnedToolchain(t *testing.T) {
	f := libatomicFake()
	rt, _, st := setup(t, f, nil)
	_, err := rt.NodeInstall(context.Background(), NodePayload{Version: "26.15.1"}, st)
	if !commands.IsPayloadError(err) || !strings.Contains(err.Error(), "requires an isolated npm/Corepack toolchain") {
		t.Fatalf("err = %v", err)
	}
	if f.Ran("dpkg-query") || f.Ran("apt-get") {
		t.Fatalf("machine touched before payload validation: %v", f.Lines())
	}
}

func TestNode26ToolchainChecksumsAndIntegrity(t *testing.T) {
	node, npm, corepack := node26Archives(t)
	hits := 0
	srv := node26Server(t, node, npm, corepack, &hits)

	// Bad npm sha256: download rejected, no npm directory left behind.
	bad := node26Payload(srv, node, npm, corepack)
	bad.NpmSHA256 = strings.Repeat("a", 64)
	f := libatomicFake()
	rt, root, st := setup(t, f, srv.Client())
	if _, err := rt.NodeInstall(context.Background(), bad, st); err == nil || !strings.Contains(err.Error(), "sha256 mismatch") {
		t.Fatalf("bad npm sha accepted: %v", err)
	}
	if _, err := os.Stat(filepath.Join(root, "opt/forest/toolchains/node/26.15.1/npm/12.2.3")); !os.IsNotExist(err) {
		t.Fatal("partial npm install left behind")
	}

	// Correct sha256 but wrong registry integrity: rejected as well.
	wrongIntegrity := node26Payload(srv, node, npm, corepack)
	wrongIntegrity.NpmIntegrity = tgzSRI([]byte("another archive"))
	f2 := libatomicFake()
	rt2, root2, st2 := setup(t, f2, srv.Client())
	if _, err := rt2.NodeInstall(context.Background(), wrongIntegrity, st2); err == nil || !strings.Contains(err.Error(), "sha512 integrity mismatch") {
		t.Fatalf("bad npm integrity accepted: %v", err)
	}
	if _, err := os.Stat(filepath.Join(root2, "opt/forest/toolchains/node/26.15.1/npm/12.2.3")); !os.IsNotExist(err) {
		t.Fatal("partial npm install left behind after integrity failure")
	}

	// Missing required binary in an archive (no npx-cli.js): rejected before installing.
	noNpx := tgz([]entry{{name: "package/bin/npm-cli.js", typ: tar.TypeReg, body: "npm12"}})
	srvBroken := node26Server(t, node, noNpx, corepack, nil)
	broken := node26Payload(srvBroken, node, noNpx, corepack)
	f3 := libatomicFake()
	rt3, root3, st3 := setup(t, f3, srvBroken.Client())
	if _, err := rt3.NodeInstall(context.Background(), broken, st3); err == nil || !strings.Contains(err.Error(), "missing bin/npx-cli.js") {
		t.Fatalf("missing npx-cli accepted: %v", err)
	}
	if _, err := os.Stat(filepath.Join(root3, "opt/forest/toolchains/node/26.15.1/npm/12.2.3")); !os.IsNotExist(err) {
		t.Fatal("partial npm install left behind after missing file")
	}
	if hits != 4 {
		t.Fatalf("unexpected downloads: %d", hits)
	}
}

func TestNodeLegacyInstallDoesNotTouchToolchainOrLibatomic(t *testing.T) {
	archive := tgz([]entry{
		{name: "node-v22.11.0-linux-x64/", typ: tar.TypeDir},
		{name: "node-v22.11.0-linux-x64/bin/node", typ: tar.TypeReg, body: "ELF22"},
	})
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v22.11.0/node-v22.11.0-linux-x64.tar.gz" {
			http.NotFound(w, r)
			return
		}
		w.Write(archive)
	}))
	defer srv.Close()
	f := &runnertest.Fake{}
	rt, root, st := setup(t, f, srv.Client())
	r, err := rt.NodeInstall(context.Background(), NodePayload{Version: "22.11.0", SHA256: tgzSum(archive), Mirror: srv.URL}, st)
	if err != nil || !r.(NodeResult).Changed {
		t.Fatal(r, err)
	}
	if len(f.Lines()) != 0 {
		t.Fatalf("legacy install ran %v", f.Lines())
	}
	if _, err := os.Stat(filepath.Join(root, "opt/forest/toolchains")); !os.IsNotExist(err) {
		t.Fatal("legacy install created a toolchain")
	}
}

func TestNode26PackageTarballURLs(t *testing.T) {
	if packageTarballURL("", "npm", "12.2.3") != "https://registry.npmjs.org/npm/-/npm-12.2.3.tgz" ||
		packageTarballURL("https://mirror.test/", "corepack", "0.37.0") != "https://mirror.test/corepack/-/corepack-0.37.0.tgz" {
		t.Fatal("mirror URL")
	}
}
