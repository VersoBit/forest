package builder

import (
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

const (
	// DefaultNodeToolchainRoot holds per-exact-version isolated Node toolchains on a builder host.
	DefaultNodeToolchainRoot = "/opt/forest/toolchains/node"
	// NodeVersionEnv carries the site's selected Node major in the build job environment (backwards compatible
	// with builders that do not know it).
	NodeVersionEnv = "FOREST_NODE_VERSION"
)

var nodeSemverRe = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+$`)

// nodeMajorOf extracts the leading numeric major from "26", "v26", "26.15.1".
func nodeMajorOf(v string) string {
	v = strings.TrimSpace(v)
	v = strings.TrimPrefix(v, "v")
	n := 0
	for n < len(v) && v[n] >= '0' && v[n] <= '9' {
		n++
	}
	if n == 0 {
		return ""
	}
	return v[:n]
}

func optInNodeMajor(major string) bool {
	n, err := strconv.Atoi(major)

	return err == nil && n >= 26
}

func requestedNodeMajor(j *job) string {
	if j == nil {
		return ""
	}
	if v := nodeMajorOf(j.NodeVersion); v != "" {
		return v
	}
	if j.Env == nil {
		return ""
	}

	return nodeMajorOf(j.Env[NodeVersionEnv])
}

func executableFile(p string) bool {
	fi, err := os.Stat(p)

	return err == nil && fi.Mode().IsRegular() && fi.Mode().Perm()&0o111 != 0
}

func (b *Builder) nodeToolchainRoot() string {
	if b.NodeToolchainRoot != "" {
		return b.NodeToolchainRoot
	}

	return DefaultNodeToolchainRoot
}

// resolveNodeToolchain finds the isolated toolchain for an opt-in Node major (26+) by scanning
// <root>/<major>.*/bin for node, npm and npx. Fails explicitly when none is installed.
func (b *Builder) resolveNodeToolchain(major string) (string, error) {
	root := b.nodeToolchainRoot()
	ents, err := os.ReadDir(root)
	if err != nil {
		return "", fmt.Errorf("Node %s toolchain is not installed on this builder: expected %s/<%s.*>/bin with npm 12.2.3 and Corepack 0.37.0", major, root, major)
	}
	type candidate struct{ version, bin string }
	var found []candidate
	for _, e := range ents {
		if !e.IsDir() || !nodeSemverRe.MatchString(e.Name()) || !strings.HasPrefix(e.Name(), major+".") {
			continue
		}
		bin := filepath.Join(root, e.Name(), "bin")
		if !executableFile(filepath.Join(bin, "node")) || !executableFile(filepath.Join(bin, "npm")) || !executableFile(filepath.Join(bin, "npx")) {
			continue
		}
		found = append(found, candidate{e.Name(), bin})
	}
	if len(found) == 0 {
		return "", fmt.Errorf("Node %s toolchain is not installed on this builder: expected %s/<%s.*>/bin with npm 12.2.3 and Corepack 0.37.0", major, root, major)
	}
	sort.Slice(found, func(i, j int) bool { return compareSemver(found[i].version, found[j].version) < 0 })

	return found[len(found)-1].bin, nil
}

// compareSemver compares "major.minor.patch" versions numerically.
func compareSemver(a, b string) int {
	as := strings.Split(a, ".")
	bs := strings.Split(b, ".")
	for i := 0; i < 3; i++ {
		ai, _ := strconv.Atoi(as[i])
		bi, _ := strconv.Atoi(bs[i])
		if ai != bi {
			return ai - bi
		}
	}
	return 0
}

// selectNodeRuntime chooses the isolated Node toolchain for an opt-in major (site selection Node 26 or the
// repository's detected Node 26) and records it on the job. Existing 22/24 builds keep their builder PATH.
func (b *Builder) selectNodeRuntime(j *job, p *Plan) error {
	requested := requestedNodeMajor(j)
	detected := nodeMajorOf(p.NodeVersion)
	desired := detected
	if optInNodeMajor(requested) {
		desired = requested
	}
	if desired == "" || !optInNodeMajor(desired) {
		return nil
	}
	bin, err := b.resolveNodeToolchain(desired)
	if err != nil {
		return err
	}
	j.nodeBin = bin
	p.NodeVersion = desired

	return nil
}

// applyRequestedOptInNode applies an explicit site Node 26 selection to a plan used for a generated Dockerfile
// (no builder toolchain is executed in Docker mode; the generated image installs npm 12.2.3 and Corepack).
func applyRequestedOptInNode(j *job, p *Plan) {
	if requested := requestedNodeMajor(j); optInNodeMajor(requested) {
		p.NodeVersion = requested
	}
}

// explicitOptInNode reports whether the job explicitly requests an opt-in Node major (26+) for a build-assets
// image; such docker jobs bypass Railpack so the generated Node 26/npm 12 Dockerfile is guaranteed.
func explicitOptInNode(j *job) bool {
	return optInNodeMajor(requestedNodeMajor(j))
}

// rewriteNodeStepCommands points top-level build commands at the isolated toolchain wrappers. exec.Command
// resolves step names through the builder's own PATH, so a per-step PATH alone is not enough.
func rewriteNodeStepCommands(p *Plan, bin string) {
	if bin == "" {
		return
	}
	for i := range p.Steps {
		if len(p.Steps[i].Cmd) == 0 {
			continue
		}
		candidate := filepath.Join(bin, p.Steps[i].Cmd[0])
		if executableFile(candidate) {
			p.Steps[i].Cmd[0] = candidate
		}
	}
}
