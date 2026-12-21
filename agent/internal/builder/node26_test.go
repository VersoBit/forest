package builder

import (
	"bytes"
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func fakeNodeToolchain(t *testing.T, versions ...string) string {
	t.Helper()
	root := t.TempDir()
	for _, v := range versions {
		bin := filepath.Join(root, v, "bin")
		if err := os.MkdirAll(bin, 0o755); err != nil {
			t.Fatal(err)
		}
		for _, tool := range []string{"node", "npm", "npx", "corepack", "pnpm", "yarn"} {
			if err := os.WriteFile(filepath.Join(bin, tool), []byte("#!/bin/sh\n"), 0o755); err != nil {
				t.Fatal(err)
			}
		}
	}
	return root
}

func TestSelectNodeRuntimeUsesIsolatedToolchainOnlyForOptIn(t *testing.T) {
	root := fakeNodeToolchain(t, "26.15.1")
	b := &Builder{NodeToolchainRoot: root}

	// Site selection Node 26 (node_version field, node_version env fallback) overrides a detected/default 22.
	j0 := &job{Job: Job{NodeVersion: "26"}}
	p0 := Plan{NodeVersion: "22"}
	if err := b.selectNodeRuntime(j0, &p0); err != nil || j0.nodeBin != filepath.Join(root, "26.15.1", "bin") || p0.NodeVersion != "26" {
		t.Fatalf("node_version field: err=%v nodeBin=%q plan=%+v", err, j0.nodeBin, p0)
	}
	j := &job{Job: Job{Env: map[string]string{NodeVersionEnv: "26"}}}
	p := Plan{NodeVersion: "22"}
	if err := b.selectNodeRuntime(j, &p); err != nil {
		t.Fatal(err)
	}
	if j.nodeBin != filepath.Join(root, "26.15.1", "bin") || p.NodeVersion != "26" {
		t.Fatalf("nodeBin=%q plan=%+v", j.nodeBin, p)
	}

	// A repository pinned to 26 selects it too.
	j2 := &job{Job: Job{Env: map[string]string{NodeVersionEnv: "22"}}}
	p2 := Plan{NodeVersion: "26"}
	if err := b.selectNodeRuntime(j2, &p2); err != nil {
		t.Fatal(err)
	}
	if j2.nodeBin != filepath.Join(root, "26.15.1", "bin") || p2.NodeVersion != "26" {
		t.Fatalf("detected 26: nodeBin=%q plan=%+v", j2.nodeBin, p2)
	}

	// Existing 22/24 defaults and pinned apps keep the builder's default Node: no toolchain, no error even
	// when no Node 26 toolchain root exists.
	empty := t.TempDir()
	b2 := &Builder{NodeToolchainRoot: empty}
	j3 := &job{Job: Job{Env: map[string]string{NodeVersionEnv: "22"}}}
	p3 := Plan{NodeVersion: "24"}
	if err := b2.selectNodeRuntime(j3, &p3); err != nil || j3.nodeBin != "" || p3.NodeVersion != "24" {
		t.Fatalf("24 selection: err=%v nodeBin=%q plan=%+v", err, j3.nodeBin, p3)
	}

	// Node 26 without an installed toolchain fails explicitly rather than silently running Node 22.
	j4 := &job{Job: Job{Env: map[string]string{NodeVersionEnv: "26"}}}
	p4 := Plan{}
	if err := b2.selectNodeRuntime(j4, &p4); err == nil || !strings.Contains(err.Error(), "Node 26 toolchain is not installed") {
		t.Fatalf("missing toolchain err = %v", err)
	}

	// An incomplete toolchain directory is not accepted either.
	if err := os.MkdirAll(filepath.Join(empty, "26.15.1", "bin"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(empty, "26.15.1", "bin", "node"), []byte("#!/bin/sh\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := b2.selectNodeRuntime(j4, &p4); err == nil || !strings.Contains(err.Error(), "Node 26 toolchain is not installed") {
		t.Fatalf("incomplete toolchain err = %v", err)
	}
}

func TestRewriteNodeStepCommandsAndBuildEnv(t *testing.T) {
	root := fakeNodeToolchain(t, "26.15.1")
	bin := filepath.Join(root, "26.15.1", "bin")
	p := Plan{Steps: []Step{
		{Name: "install", Cmd: []string{"npm", "ci", "--include=dev"}},
		{Name: "build", Cmd: []string{"npx", "vite", "build"}},
		{Name: "prune", Cmd: []string{"pnpm", "prune", "--prod"}},
		{Name: "enable", Cmd: []string{"corepack", "enable", "pnpm"}},
		{Name: "shell", Cmd: []string{"sh", "-c", "npm run build"}},
	}}
	rewriteNodeStepCommands(&p, bin)
	got := []string{}
	for _, s := range p.Steps {
		got = append(got, strings.Join(s.Cmd, " "))
	}
	want := []string{
		filepath.Join(bin, "npm") + " ci --include=dev",
		filepath.Join(bin, "npx") + " vite build",
		filepath.Join(bin, "pnpm") + " prune --prod",
		filepath.Join(bin, "corepack") + " enable pnpm",
		"sh -c npm run build",
	}
	if strings.Join(got, "|") != strings.Join(want, "|") {
		t.Fatalf("got  %v\nwant %v", got, want)
	}

	env := strings.Join((&Builder{CacheDir: "/cache"}).buildEnv(&job{
		Job:     Job{Env: map[string]string{NodeVersionEnv: "26"}},
		cache:   "/cache",
		binDir:  "/ws/bin",
		nodeBin: bin,
	}), "\n")
	if !strings.Contains(env, "PATH=/ws/bin"+string(os.PathListSeparator)+bin+string(os.PathListSeparator)) {
		t.Fatalf("env PATH: %s", env)
	}
	if !strings.Contains(env, "FOREST_NODE_VERSION=26") {
		t.Fatalf("env missing Node version: %s", env)
	}
}

func TestViaCorepackConsultsToolchainDirectory(t *testing.T) {
	root := fakeNodeToolchain(t, "26.15.1")
	bin := filepath.Join(root, "26.15.1", "bin")
	lookPath := func(name string) (string, error) { return "", errors.New("not found") }
	plan := func() Plan {
		return Plan{PackageManager: "pnpm", Steps: []Step{{Name: "pnpm install", Cmd: []string{"pnpm", "install"}}}}
	}
	// The toolchain has its own pnpm wrapper: no per-job corepack shims needed.
	p := plan()
	if (&Builder{LookPath: lookPath}).viaCorepack(&p, "/ws/bin", bin) {
		t.Fatal("expected the toolchain pnpm wrapper to be used")
	}

	// Toolchain has corepack but no pnpm wrapper: corepack shims are enabled into binDir.
	corepackOnly := t.TempDir()
	if err := os.MkdirAll(filepath.Join(corepackOnly, "26.15.1", "bin"), 0o755); err != nil {
		t.Fatal(err)
	}
	for _, tool := range []string{"node", "npm", "npx", "corepack"} {
		if err := os.WriteFile(filepath.Join(corepackOnly, "26.15.1", "bin", tool), []byte("#!/bin/sh\n"), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	p = plan()
	if !(&Builder{LookPath: lookPath}).viaCorepack(&p, "/ws/bin", filepath.Join(corepackOnly, "26.15.1", "bin")) {
		t.Fatal("expected corepack shims")
	}
	if p.Steps[0].Cmd[0] != "corepack" || p.Steps[1].Cmd[0] != "/ws/bin/pnpm" {
		t.Fatalf("steps = %+v", p.Steps)
	}
}

func TestGeneratedDockerfileNode26InstallsPinnedToolchain(t *testing.T) {
	p := Plan{
		Runtime: "node", NodeVersion: "26", PackageManager: "pnpm", StartCommand: "pnpm run start", Port: 3000,
		Steps: []Step{
			{Name: "pnpm install", Cmd: []string{"pnpm", "install", "--frozen-lockfile"}},
			{Name: "build", Cmd: []string{"pnpm", "run", "build"}},
		},
	}
	content, err := GenerateDockerfile(p)
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"FROM node:26-slim",
		"ADD --checksum=sha256:" + node26NpmSHA256 + " https://registry.npmjs.org/npm/-/npm-12.2.3.tgz /tmp/npm-12.2.3.tgz",
		"ADD --checksum=sha256:" + node26CorepackSHA256 + " https://registry.npmjs.org/corepack/-/corepack-0.37.0.tgz /tmp/corepack-0.37.0.tgz",
		"tar -xzf /tmp/npm-12.2.3.tgz -C /usr/local/lib/node_modules/npm --strip-components=1",
		"tar -xzf /tmp/corepack-0.37.0.tgz -C /usr/local/lib/node_modules/corepack --strip-components=1",
		"ln -sf ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx",
		"RUN corepack enable",
		`CMD ["sh", "-c", "pnpm run start"]`,
	} {
		if !strings.Contains(content, want) {
			t.Fatalf("missing %q in\n%s", want, content)
		}
	}
	// A PHP site with Node 26 assets installs the pinned toolchain in its assets stage too.
	php := Plan{Runtime: "php", PHPVersion: "8.4", NodeVersion: "26", PackageManager: "npm", Port: 8080, Entrypoint: "public/index.php",
		Steps: []Step{{Name: "npm install", Cmd: []string{"npm", "ci"}}, {Name: "build assets", Cmd: []string{"npm", "run", "build"}}}}
	phpFile, err := GenerateDockerfile(php)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(phpFile, "FROM node:26-slim AS assets") || !strings.Contains(phpFile, "npm-12.2.3.tgz") || !strings.Contains(phpFile, "corepack-0.37.0.tgz") {
		t.Fatalf("PHP assets Dockerfile:\n%s", phpFile)
	}

	plain, err := GenerateDockerfile(Plan{Runtime: "node", NodeVersion: "22", PackageManager: "npm", StartCommand: "npm run start", Port: 3000})
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(plain, "ADD --checksum") || strings.Contains(plain, "node:26") {
		t.Fatalf("22 image changed:\n%s", plain)
	}
}

func TestNativeBuildNode26UsesIsolatedToolchainAndManifest(t *testing.T) {
	root := fakeNodeToolchain(t, "26.15.1")
	bin := filepath.Join(root, "26.15.1", "bin")
	f := &runnertest.Fake{}
	fakeGit(t, f, filepath.Join(fixtures, "next"))
	b := newBuilder(t, f)
	b.NodeToolchainRoot = root
	var out bytes.Buffer
	job := Job{
		ID: "01JBUILD0000000000000000N6", Mode: ModeNative,
		Repo:        Repo{URL: "https://github.com/acme/app.git", Ref: "main"},
		NodeVersion: "26",
		Env:         map[string]string{NodeVersionEnv: "26"},
	}
	res, err := b.Build(context.Background(), job, NewNDJSONSink(&out))
	if err != nil {
		t.Fatalf("%v\n%s", err, out.String())
	}
	if res.Manifest == nil || res.Manifest.NodeVersion != "26" {
		t.Fatalf("manifest = %+v", res.Manifest)
	}
	foundPnpm := false
	for _, c := range f.Calls() {
		if strings.HasPrefix(c.Line, filepath.Join(bin, "pnpm")+" ") {
			foundPnpm = true
			env := strings.Join(c.Env, "\n")
			if !strings.Contains(env, "PATH="+bin+string(os.PathListSeparator)) || !strings.Contains(env, "FOREST_NODE_VERSION=26") {
				t.Fatalf("step env = %s", env)
			}
		}
	}
	if !foundPnpm {
		t.Fatalf("expected an absolute toolchain pnpm command, got:\n%s", strings.Join(f.Lines(), "\n"))
	}
}

func TestNativeBuildNode26FailsExplicitlyWithoutToolchain(t *testing.T) {
	f := &runnertest.Fake{}
	fakeGit(t, f, filepath.Join(fixtures, "next"))
	b := newBuilder(t, f)
	b.NodeToolchainRoot = t.TempDir()
	var out bytes.Buffer
	_, err := b.Build(context.Background(), Job{
		ID: "01JBUILD0000000000000000N7", Mode: ModeNative,
		Repo: Repo{URL: "https://github.com/acme/app.git", Ref: "main"},
		Env:  map[string]string{NodeVersionEnv: "26"},
	}, NewNDJSONSink(&out))
	if err == nil || !strings.Contains(err.Error(), "Node 26 toolchain is not installed") {
		t.Fatalf("err = %v", err)
	}
}

func TestApplyRequestedOptInNodeForGeneratedDockerfile(t *testing.T) {
	j := &job{Job: Job{Env: map[string]string{NodeVersionEnv: "26"}}}
	p := Plan{Runtime: "node", NodeVersion: "22", PackageManager: "npm", StartCommand: "npm run start", Port: 3000}
	applyRequestedOptInNode(j, &p)
	if p.NodeVersion != "26" {
		t.Fatalf("node version = %q", p.NodeVersion)
	}
	content, err := GenerateDockerfile(p)
	if err != nil || !strings.Contains(content, "FROM node:26-slim") || !strings.Contains(content, "npm-12.2.3.tgz") {
		t.Fatalf("%v\n%s", err, content)
	}
	// Existing versions without an opt-in selection keep the detected version.
	p22 := Plan{Runtime: "node", NodeVersion: "22"}
	applyRequestedOptInNode(&job{Job: Job{Env: map[string]string{NodeVersionEnv: "22"}}}, &p22)
	if p22.NodeVersion != "22" {
		t.Fatalf("22 node version = %q", p22.NodeVersion)
	}
}

func TestNativeBuildNode22KeepsDefaultBuilderNode(t *testing.T) {
	f := &runnertest.Fake{}
	fakeGit(t, f, filepath.Join(fixtures, "next"))
	b := newBuilder(t, f)
	emptyRoot := t.TempDir()
	b.NodeToolchainRoot = emptyRoot
	var out bytes.Buffer
	res, err := b.Build(context.Background(), Job{
		ID: "01JBUILD0000000000000000N8", Mode: ModeNative,
		Repo: Repo{URL: "https://github.com/acme/app.git", Ref: "main"},
		Env:  map[string]string{NodeVersionEnv: "22"},
	}, NewNDJSONSink(&out))
	if err != nil {
		t.Fatalf("%v\n%s", err, out.String())
	}
	if res.Manifest == nil || res.Manifest.NodeVersion != "22" {
		t.Fatalf("manifest = %+v", res.Manifest)
	}
	for _, c := range f.Calls() {
		if strings.Contains(c.Line, filepath.Join(emptyRoot, "26")) {
			t.Fatalf("22 build used a Node 26 toolchain: %s", c.Line)
		}
		env := strings.Join(c.Env, "\n")
		if strings.Contains(env, filepath.Join(emptyRoot, "26")) {
			t.Fatalf("22 build env used a Node 26 toolchain: %s", env)
		}
	}
}

func missingLookup(name string) (string, error) {
	return "", errors.New(name + " not found")
}

func TestDockerExplicitNode26BypassesRailpackForGeneratedDockerfile(t *testing.T) {
	f := &runnertest.Fake{}
	fakeGit(t, f, filepath.Join(fixtures, "next"))
	var dockerfile string
	f.OnFunc("docker buildx build", func(c runnertest.Call) (runner.Result, error) {
		for i, a := range c.Args {
			if a == "--file" {
				b, _ := os.ReadFile(c.Args[i+1])
				dockerfile = string(b)
			}
		}
		return writeMetadata(c)
	})
	b := newBuilder(t, f)
	b.LookPath = func(name string) (string, error) {
		if name == "docker" || name == "railpack" {
			return "/usr/bin/" + name, nil
		}
		return missingLookup(name)
	}
	var out bytes.Buffer
	res, err := b.Build(context.Background(), Job{
		ID: "01JBUILD0000000000000000DA", Mode: ModeDocker,
		Repo: Repo{URL: "https://github.com/acme/app.git"}, NodeVersion: "26",
		Env:    map[string]string{NodeVersionEnv: "26"},
		Docker: &DockerSpec{Image: "r.test/web:1"},
	}, NewNDJSONSink(&out))
	if err != nil {
		t.Fatalf("%v\n%s", err, out.String())
	}
	if f.Ran("railpack prepare") {
		t.Fatalf("railpack used for explicit Node 26 job: %v", f.Lines())
	}
	for _, want := range []string{"FROM node:26-slim", "npm-12.2.3.tgz", "corepack-0.37.0.tgz", "FROM node:26"} {
		if !strings.Contains(dockerfile, want) {
			t.Fatalf("generated Dockerfile missing %q:\n%s", want, dockerfile)
		}
	}
	if res.Image == nil || res.Image.Digest != digest {
		t.Fatalf("image = %+v", res.Image)
	}
}

func TestDockerExplicitAndRepoDockerfilesStillWinForNode26(t *testing.T) {
	for _, tc := range []struct {
		name, repoFile, specFile string
	}{
		{"repo Dockerfile", "Dockerfile", ""},
		{"explicit Dockerfile", "", "docker/custom.Dockerfile"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			f := &runnertest.Fake{}
			fx := t.TempDir()
			copyDir(t, filepath.Join(fixtures, "next"), fx)
			if tc.repoFile != "" {
				if err := os.WriteFile(filepath.Join(fx, tc.repoFile), []byte("FROM node:24-slim\n"), 0o644); err != nil {
					t.Fatal(err)
				}
			}
			if tc.specFile != "" {
				if err := os.MkdirAll(filepath.Join(fx, filepath.Dir(tc.specFile)), 0o755); err != nil {
					t.Fatal(err)
				}
				if err := os.WriteFile(filepath.Join(fx, tc.specFile), []byte("FROM node:24-slim\n"), 0o644); err != nil {
					t.Fatal(err)
				}
			}
			fakeGit(t, f, fx)
			var buildLine string
			f.OnFunc("docker buildx build", func(c runnertest.Call) (runner.Result, error) {
				buildLine = c.Line
				return writeMetadata(c)
			})
			b := newBuilder(t, f)
			b.LookPath = func(name string) (string, error) {
				if name == "docker" || name == "railpack" {
					return "/usr/bin/" + name, nil
				}
				return missingLookup(name)
			}
			_, err := b.Build(context.Background(), Job{
				ID: "01JBUILD0000000000000000DB", Mode: ModeDocker,
				Repo: Repo{URL: "https://github.com/acme/app.git"}, NodeVersion: "26",
				Docker: &DockerSpec{Image: "r.test/web:1", Dockerfile: tc.specFile},
			}, NewNDJSONSink(&bytes.Buffer{}))
			if err != nil {
				t.Fatal(err)
			}
			if f.Ran("railpack prepare") {
				t.Fatalf("railpack used although a Dockerfile exists: %v", f.Lines())
			}
			wantDockerfile := tc.repoFile
			if tc.specFile != "" {
				wantDockerfile = tc.specFile
			}
			if !strings.Contains(buildLine, filepath.Join("src", filepath.FromSlash(wantDockerfile))+" ") {
				t.Fatalf("docker build did not use %s: %s", wantDockerfile, buildLine)
			}
		})
	}
}

func TestNativeBuildNode26CustomCommandsPreferToolchainOverJobPath(t *testing.T) {
	root := fakeNodeToolchain(t, "26.15.1")
	bin := filepath.Join(root, "26.15.1", "bin")
	f := &runnertest.Fake{}
	fakeGit(t, f, filepath.Join(fixtures, "next"))
	b := newBuilder(t, f)
	b.NodeToolchainRoot = root
	var out bytes.Buffer
	res, err := b.Build(context.Background(), Job{
		ID: "01JBUILD0000000000000000N9", Mode: ModeNative,
		Repo:        Repo{URL: "https://github.com/acme/app.git", Ref: "main"},
		NodeVersion: "26",
		Env:         map[string]string{NodeVersionEnv: "26", "PATH": "/custom/bin:/usr/bin"},
		Native: &NativeSpec{
			InstallCommand: "echo custom-install",
			BuildCommand:   "echo custom-build",
		},
	}, NewNDJSONSink(&out))
	if err != nil {
		t.Fatalf("%v\n%s", err, out.String())
	}
	if res.Manifest == nil || res.Manifest.NodeVersion != "26" {
		t.Fatalf("manifest = %+v", res.Manifest)
	}
	seen := 0
	for _, c := range f.Calls() {
		if c.Name != "sh" || (!strings.Contains(c.Line, "custom-install") && !strings.Contains(c.Line, "custom-build")) {
			continue
		}
		seen++
		var paths []string
		for _, e := range c.Env {
			if strings.HasPrefix(e, "PATH=") {
				paths = append(paths, strings.TrimPrefix(e, "PATH="))
			}
		}
		if len(paths) != 1 {
			t.Fatalf("expected one PATH entry, got %v", paths)
		}
		wantPrefix := bin + string(os.PathListSeparator) + "/custom/bin:/usr/bin"
		if !strings.HasPrefix(paths[0], wantPrefix) {
			t.Fatalf("custom command PATH = %q, want prefix %q", paths[0], wantPrefix)
		}
	}
	if seen != 2 {
		t.Fatalf("custom install/build commands = %d: %v", seen, f.Lines())
	}
}

func TestNativeBuildPhpNode26BuildHintFailsExplicitlyWithoutToolchain(t *testing.T) {
	f := &runnertest.Fake{}
	fakeGit(t, f, filepath.Join(fixtures, "laravel"))
	b := newBuilder(t, f)
	b.NodeToolchainRoot = t.TempDir()
	var out bytes.Buffer
	_, err := b.Build(context.Background(), Job{
		ID: "01JBUILD0000000000000000NA", Mode: ModeNative,
		Repo:        Repo{URL: "https://github.com/acme/php.git", Ref: "main"},
		NodeVersion: "26",
		Env:         map[string]string{NodeVersionEnv: "26"},
	}, NewNDJSONSink(&out))
	if err == nil || !strings.Contains(err.Error(), "Node 26 toolchain is not installed") {
		t.Fatalf("err = %v\n%s", err, out.String())
	}
}
