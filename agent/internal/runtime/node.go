package runtime

import (
	"archive/tar"
	"bufio"
	"compress/gzip"
	"context"
	"crypto/sha512"
	"encoding/base64"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/system"
)

// NodePayload is runtime.node.install.
type NodePayload struct {
	Version string `json:"version"`
	SHA256  string `json:"sha256"`
	Default bool   `json:"default"`
	Mirror  string `json:"mirror"`

	// Opt-in isolated toolchain (Node 26+): npm 12.2.3 with npx and Corepack 0.37.0 for project-pinned pnpm/yarn.
	NpmVersion        string `json:"npm_version,omitempty"`
	NpmSHA256         string `json:"npm_sha256,omitempty"`
	NpmIntegrity      string `json:"npm_integrity,omitempty"`
	NpmMirror         string `json:"npm_mirror,omitempty"`
	CorepackVersion   string `json:"corepack_version,omitempty"`
	CorepackSHA256    string `json:"corepack_sha256,omitempty"`
	CorepackIntegrity string `json:"corepack_integrity,omitempty"`
	CorepackMirror    string `json:"corepack_mirror,omitempty"`
}

// NodeResult is its result.
type NodeResult struct {
	Changed bool   `json:"changed"`
	Prefix  string `json:"prefix"`
}

const (
	nodeInstallRoot   = "/opt/forest/node"
	nodeToolchainRoot = "/opt/forest/toolchains/node"
	npmRegistryBase   = "https://registry.npmjs.org"
)

var (
	semver = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+$`)
	hex64  = regexp.MustCompile(`^[a-f0-9]{64}$`)
	sri512 = regexp.MustCompile(`^sha512-[A-Za-z0-9+/]+={0,2}$`)
)

func nodeArch(a string) (string, error) {
	switch a {
	case "amd64":
		return "x64", nil
	case "arm64":
		return "arm64", nil
	}
	return "", fmt.Errorf("unsupported arch %s", a)
}

func nodeMajor(version string) int {
	major, _, _ := strings.Cut(version, ".")
	n, _ := strconv.Atoi(major)
	return n
}

func nodeRequiresToolchain(version string) bool {
	return nodeMajor(version) >= 26
}

func hasNodeToolchain(p NodePayload) bool {
	return p.NpmVersion != "" || p.NpmSHA256 != "" || p.NpmIntegrity != "" || p.NpmMirror != "" ||
		p.CorepackVersion != "" || p.CorepackSHA256 != "" || p.CorepackIntegrity != "" || p.CorepackMirror != ""
}

func validateNodeToolchain(p NodePayload) error {
	if !hasNodeToolchain(p) {
		if nodeRequiresToolchain(p.Version) {
			return fmt.Errorf("Node %s requires an isolated npm/Corepack toolchain (npm_version, npm_sha256, corepack_version, corepack_sha256)", p.Version)
		}
		return nil
	}
	if !semver.MatchString(p.NpmVersion) {
		return fmt.Errorf("invalid npm_version %q", p.NpmVersion)
	}
	if !hex64.MatchString(p.NpmSHA256) {
		return fmt.Errorf("npm_sha256 must be a lowercase 64-character sha256")
	}
	if p.NpmIntegrity != "" && !sri512.MatchString(p.NpmIntegrity) {
		return fmt.Errorf("invalid npm_integrity %q", p.NpmIntegrity)
	}
	if !semver.MatchString(p.CorepackVersion) {
		return fmt.Errorf("invalid corepack_version %q", p.CorepackVersion)
	}
	if !hex64.MatchString(p.CorepackSHA256) {
		return fmt.Errorf("corepack_sha256 must be a lowercase 64-character sha256")
	}
	if p.CorepackIntegrity != "" && !sri512.MatchString(p.CorepackIntegrity) {
		return fmt.Errorf("invalid corepack_integrity %q", p.CorepackIntegrity)
	}
	return nil
}

// NodeInstall installs an official Node.js tarball into /opt/forest/node/<version>. For opted-in Node 26+
// releases it also installs the isolated, checksum-pinned toolchain (npm/npx and Corepack) and libatomic1; the
// per-version toolchain never changes the server's global /usr/local/bin default unless Default is set.
func (rt *Runtime) NodeInstall(ctx context.Context, p NodePayload, st commands.Stream) (any, error) {
	if !semver.MatchString(p.Version) {
		return nil, &commands.PayloadError{Err: fmt.Errorf("invalid node version %q", p.Version)}
	}
	if err := validateNodeToolchain(p); err != nil {
		return nil, &commands.PayloadError{Err: err}
	}
	mirror := strings.TrimRight(p.Mirror, "/")
	if mirror == "" {
		mirror = "https://nodejs.org/dist"
	}
	arch, err := nodeArch(rt.d.Arch)
	if err != nil {
		return nil, err
	}
	if nodeRequiresToolchain(p.Version) {
		if err := rt.ensureLibatomic(ctx, st); err != nil {
			return nil, err
		}
	}
	prefix := nodeInstallRoot + "/" + p.Version
	res := NodeResult{Prefix: prefix}
	if !rt.d.FS.Exists(prefix + "/bin/node") {
		name := fmt.Sprintf("node-v%s-linux-%s.tar.gz", p.Version, arch)
		base := mirror + "/v" + p.Version + "/"
		sum := p.SHA256
		if sum == "" {
			if sum, err = rt.shasum(ctx, base+"SHASUMS256.txt", name); err != nil {
				return nil, err
			}
		}
		if err := rt.d.FS.MkdirAll(nodeInstallRoot, 0o755); err != nil {
			return nil, err
		}
		tmpDir, err := os.MkdirTemp(rt.d.FS.P(nodeInstallRoot), ".dl-")
		if err != nil {
			return nil, err
		}
		defer os.RemoveAll(tmpDir)
		fmt.Fprintf(st.Stdout(), "downloading %s\n", base+name)
		tgz := filepath.Join(tmpDir, name)
		if _, _, err := Download(ctx, rt.d.HTTP, base+name, sum, tgz, 0o644, nil); err != nil {
			return nil, err
		}
		f, err := os.Open(tgz)
		if err != nil {
			return nil, err
		}
		out := filepath.Join(tmpDir, "tree")
		err = ExtractTarGz(f, out, 1)
		f.Close()
		if err != nil {
			return nil, err
		}
		if rt.d.FS.Exists(prefix) {
			// A previous interrupted install left a directory without bin/node: replace it atomically below.
			if err := os.RemoveAll(rt.d.FS.P(prefix)); err != nil {
				return nil, err
			}
		}
		if err := os.Rename(out, rt.d.FS.P(prefix)); err != nil {
			return nil, err
		}
		res.Changed = true
	}
	toolchainBin := ""
	if hasNodeToolchain(p) {
		changed, err := rt.installNodeToolchain(ctx, p, prefix, st)
		if err != nil {
			return nil, err
		}
		res.Changed = res.Changed || changed
		toolchainBin = nodeToolchainRoot + "/" + p.Version + "/bin"
	}
	if p.Default {
		source := prefix + "/bin"
		if toolchainBin != "" && rt.d.FS.Exists(toolchainBin+"/node") {
			source = toolchainBin
		}
		for _, b := range []string{"node", "npm", "npx", "corepack"} {
			candidate := source + "/" + b
			if !rt.d.FS.Exists(candidate) {
				continue
			}
			c, err := EnsureSymlink(rt.d.FS, "/usr/local/bin/"+b, candidate)
			if err != nil {
				return nil, err
			}
			res.Changed = res.Changed || c
		}
	}
	return res, nil
}

// ensureLibatomic installs libatomic1, which both official Node 26 Linux binaries link against, when missing.
func (rt *Runtime) ensureLibatomic(ctx context.Context, st commands.Stream) error {
	apt := system.AptFor(rt.d.Runner, rt.d.FS, st)
	miss, err := apt.Missing(ctx, []string{"libatomic1"})
	if err != nil {
		return err
	}
	if len(miss) == 0 {
		return nil
	}
	if err := apt.Update(ctx); err != nil {
		return err
	}
	return apt.InstallRaw(ctx, miss, "--no-install-recommends")
}

// installNodeToolchain installs the isolated npm/npx and Corepack tarballs and writes the per-version wrappers
// under /opt/forest/toolchains/node/<node version>/bin. It never touches /usr/local/bin.
func (rt *Runtime) installNodeToolchain(ctx context.Context, p NodePayload, nodePrefix string, st commands.Stream) (bool, error) {
	toolchainBase := nodeToolchainRoot + "/" + p.Version
	npmDir := toolchainBase + "/npm/" + p.NpmVersion
	corepackDir := toolchainBase + "/corepack/" + p.CorepackVersion
	changed := false

	c, err := rt.installToolchainTarball(ctx, st,
		packageTarballURL(p.NpmMirror, "npm", p.NpmVersion), p.NpmSHA256, p.NpmIntegrity, npmDir,
		[]string{"bin/npm-cli.js", "bin/npx-cli.js"})
	if err != nil {
		return false, err
	}
	changed = changed || c

	c, err = rt.installToolchainTarball(ctx, st,
		packageTarballURL(p.CorepackMirror, "corepack", p.CorepackVersion), p.CorepackSHA256, p.CorepackIntegrity, corepackDir,
		[]string{"dist/corepack.js", "dist/pnpm.js", "dist/yarn.js"})
	if err != nil {
		return false, err
	}
	changed = changed || c

	bin := toolchainBase + "/bin"
	if err := rt.d.FS.MkdirAll(bin, 0o755); err != nil {
		return changed, err
	}
	c, err = EnsureSymlink(rt.d.FS, bin+"/node", nodePrefix+"/bin/node")
	if err != nil {
		return changed, err
	}
	changed = changed || c

	node := nodePrefix + "/bin/node"
	wrappers := []struct {
		name   string
		target string
	}{
		{"npm", npmDir + "/bin/npm-cli.js"},
		{"npx", npmDir + "/bin/npx-cli.js"},
		{"corepack", corepackDir + "/dist/corepack.js"},
		{"pnpm", corepackDir + "/dist/pnpm.js"},
		{"pnpx", corepackDir + "/dist/pnpx.js"},
		{"yarn", corepackDir + "/dist/yarn.js"},
		{"yarnpkg", corepackDir + "/dist/yarnpkg.js"},
	}
	for _, w := range wrappers {
		if !rt.d.FS.Exists(w.target) {
			if w.name == "pnpm" || w.name == "yarn" {
				return changed, fmt.Errorf("Corepack %s distribution is missing %s", p.CorepackVersion, w.target)
			}
			continue
		}
		script := fmt.Sprintf("#!/bin/sh\nexec %q %q \"$@\"\n", node, w.target)
		c, err := rt.d.FS.WriteFile(bin+"/"+w.name, []byte(script), 0o755)
		if err != nil {
			return changed, err
		}
		changed = changed || c
	}
	return changed, nil
}

func packageTarballURL(mirror, pkg, version string) string {
	base := strings.TrimRight(strings.TrimSpace(mirror), "/")
	if base == "" {
		base = npmRegistryBase
	}
	return base + "/" + pkg + "/-/" + pkg + "-" + version + ".tgz"
}

func (rt *Runtime) installToolchainTarball(ctx context.Context, st commands.Stream, url, wantSHA, integrity, dest string, required []string) (bool, error) {
	complete := func() bool {
		for _, rel := range required {
			if !rt.d.FS.Exists(dest + "/" + filepath.ToSlash(rel)) {
				return false
			}
		}
		return true
	}
	if complete() {
		return false, nil
	}
	if rt.d.FS.Exists(dest) {
		return false, fmt.Errorf("incomplete toolchain package at %s (missing %s)", dest, strings.Join(required, ", "))
	}
	parent := path.Dir(dest)
	if err := rt.d.FS.MkdirAll(parent, 0o755); err != nil {
		return false, err
	}
	tmpDir, err := os.MkdirTemp(rt.d.FS.P(parent), ".dl-")
	if err != nil {
		return false, err
	}
	defer os.RemoveAll(tmpDir)
	fmt.Fprintf(st.Stdout(), "downloading %s\n", url)
	archive := filepath.Join(tmpDir, path.Base(url))
	if _, _, err := Download(ctx, rt.d.HTTP, url, wantSHA, archive, 0o644, nil); err != nil {
		return false, err
	}
	if integrity != "" {
		if err := verifySHA512Integrity(archive, integrity); err != nil {
			return false, err
		}
	}
	f, err := os.Open(archive)
	if err != nil {
		return false, err
	}
	tree := filepath.Join(tmpDir, "tree")
	err = ExtractTarGz(f, tree, 1)
	f.Close()
	if err != nil {
		return false, err
	}
	for _, rel := range required {
		st, err := os.Stat(filepath.Join(tree, filepath.FromSlash(rel)))
		if err != nil || !st.Mode().IsRegular() {
			return false, fmt.Errorf("%s: missing %s", url, rel)
		}
	}
	if err := os.Rename(tree, rt.d.FS.P(dest)); err != nil {
		return false, err
	}
	return true, nil
}

func verifySHA512Integrity(file, integrity string) error {
	f, err := os.Open(file)
	if err != nil {
		return err
	}
	defer f.Close()
	h := sha512.New()
	if _, err := io.Copy(h, f); err != nil {
		return err
	}
	got := "sha512-" + base64.StdEncoding.EncodeToString(h.Sum(nil))
	if got != integrity {
		return fmt.Errorf("sha512 integrity mismatch for %s: got %s, want %s", filepath.Base(file), got, integrity)
	}
	return nil
}

func (rt *Runtime) shasum(ctx context.Context, url, name string) (string, error) {
	tmp, err := os.CreateTemp("", "shasums-")
	if err != nil {
		return "", err
	}
	tmp.Close()
	defer os.Remove(tmp.Name())
	if _, _, err := Download(ctx, rt.d.HTTP, url, "", tmp.Name(), 0o644, nil); err != nil {
		return "", err
	}
	f, err := os.Open(tmp.Name())
	if err != nil {
		return "", err
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		fs := strings.Fields(sc.Text())
		if len(fs) == 2 && fs[1] == name {
			return fs[0], nil
		}
	}
	return "", fmt.Errorf("%s not listed in %s", name, url)
}

// EnsureSymlink atomically points link (host path) at target (host path, stored unrooted).
func EnsureSymlink(fs hostfs.FS, link, target string) (bool, error) {
	if cur, err := os.Readlink(fs.P(link)); err == nil && cur == target {
		return false, nil
	}
	if err := fs.MkdirAll(path.Dir(link), 0o755); err != nil {
		return false, err
	}
	tmp := fs.P(link) + ".forest-tmp"
	os.Remove(tmp)
	if err := os.Symlink(target, tmp); err != nil {
		return false, err
	}
	return true, os.Rename(tmp, fs.P(link))
}

// ExtractTarGz safely extracts a gzip tarball into dst, stripping `strip` leading path components.
// Absolute paths, ".." escapes and links pointing outside dst are rejected.
func ExtractTarGz(r io.Reader, dst string, strip int) error {
	gz, err := gzip.NewReader(r)
	if err != nil {
		return err
	}
	defer gz.Close()
	return ExtractTar(gz, dst, strip)
}

// ExtractTar is ExtractTarGz without decompression.
func ExtractTar(r io.Reader, dst string, strip int) error {
	if err := os.MkdirAll(dst, 0o755); err != nil {
		return err
	}
	root, err := filepath.Abs(dst)
	if err != nil {
		return err
	}
	inside := func(p string) bool {
		return p == root || strings.HasPrefix(p, root+string(filepath.Separator))
	}
	tr := tar.NewReader(r)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return nil
		}
		if err != nil {
			return err
		}
		name := h.Name
		if strings.HasPrefix(name, "/") {
			return fmt.Errorf("tar: absolute path %q", name)
		}
		for _, part := range strings.Split(name, "/") {
			if part == ".." {
				return fmt.Errorf("tar: path traversal in %q", name)
			}
		}
		parts := strings.Split(strings.Trim(path.Clean(name), "/"), "/")
		if len(parts) <= strip {
			continue
		}
		rel := filepath.Join(parts[strip:]...)
		target := filepath.Join(root, rel)
		if !inside(target) {
			return fmt.Errorf("tar: path escapes destination: %q", name)
		}
		mode := os.FileMode(h.Mode).Perm()
		switch h.Typeflag {
		case tar.TypeDir:
			if err := os.MkdirAll(target, mode|0o700); err != nil {
				return err
			}
		case tar.TypeReg:
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			f, err := os.OpenFile(target, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, mode)
			if err != nil {
				return err
			}
			if _, err := io.Copy(f, tr); err != nil {
				f.Close()
				return err
			}
			if err := f.Close(); err != nil {
				return err
			}
		case tar.TypeSymlink:
			if filepath.IsAbs(h.Linkname) {
				return fmt.Errorf("tar: absolute symlink %q -> %q", name, h.Linkname)
			}
			if !inside(filepath.Join(filepath.Dir(target), h.Linkname)) {
				return fmt.Errorf("tar: symlink escapes destination: %q -> %q", name, h.Linkname)
			}
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			os.Remove(target)
			if err := os.Symlink(h.Linkname, target); err != nil {
				return err
			}
		case tar.TypeLink:
			lp := strings.Split(strings.Trim(path.Clean(h.Linkname), "/"), "/")
			if len(lp) <= strip || strings.Contains(h.Linkname, "..") {
				return fmt.Errorf("tar: bad hardlink %q", h.Linkname)
			}
			src := filepath.Join(root, filepath.Join(lp[strip:]...))
			if !inside(src) {
				return fmt.Errorf("tar: hardlink escapes destination: %q", h.Linkname)
			}
			os.Remove(target)
			if err := os.Link(src, target); err != nil {
				return err
			}
		default:
			// devices, fifos etc. are skipped
		}
	}
}
