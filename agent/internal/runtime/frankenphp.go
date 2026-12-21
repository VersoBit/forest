package runtime

import (
	"context"
	"fmt"
	"os"
	"sort"
	"strings"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/localedge"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/system"
)

// FrankenPHPPayload is runtime.frankenphp.configure.
type FrankenPHPPayload struct {
	Version string         `json:"version"`
	SHA256  string         `json:"sha256"`
	INI     map[string]any `json:"ini"`
	AsEdge  *bool          `json:"as_edge"`
	// Mirror replaces the release download base (default https://github.com/php/frankenphp/releases/download):
	// <mirror>/v<version>/frankenphp-linux-<arch>-gnu.
	Mirror string `json:"mirror"`
	// EdgeGroups are extra groups for the edge user (set by provisioning, not the wire payload): PHP runs
	// as the edge user under FrankenPHP and must read site .env files and write storage/.
	EdgeGroups []string `json:"-"`
	// PHPVersion installs a versioned, isolated executable for this embedded PHP release (8.6 -> /opt/forest/frankenphp/1.14.2/frankenphp).
	// It never replaces /usr/local/bin/frankenphp, its marker, the shared php.ini or forest-edge.service.
	PHPVersion string `json:"php_version,omitempty"`
}

// BinaryResult is {changed, binary}.
type BinaryResult struct {
	Changed bool   `json:"changed"`
	Binary  string `json:"binary"`
}

// Paths shared with the edge package.
const (
	FrankenPHPBinary  = "/usr/local/bin/frankenphp"
	FrankenPHPRoot    = "/opt/forest/frankenphp"
	FrankenPHPIniRoot = "/etc/forest/frankenphp"
	EdgeUnitPath      = "/etc/systemd/system/forest-edge.service"
	EdgeBootstrap     = "/etc/forest/caddy/bootstrap.json"
	frankenMarker     = "/etc/forest/frankenphp.version"
	frankenStaging    = FrankenPHPBinary + ".new"
)

// managedFrankenPHPSHA256 holds the upstream GNU release checksums for the shared edge release (1.13.6, embedded PHP
// 8.5), keyed by GOARCH. A server whose architecture was unknown to the control plane (no sha256 in the plan) still
// gets a verified download from its own architecture.
var managedFrankenPHPSHA256 = map[string]string{
	"amd64": "6fab090e78c2b2da0ba80877113f24d31b831a5ecbeb72ea069dd49f5e5c3174",
	"arm64": "b5e7ac2b78cf7ce806051c5c9d85fd757c126cd36e9a17767fcbd4b1c6119803",
}

// managedFrankenPHPSHA256ByVersion holds the verified GNU release checksums for every managed release.
var managedFrankenPHPSHA256ByVersion = map[string]map[string]string{
	"1.13.6": managedFrankenPHPSHA256,
	// FrankenPHP 1.14.2 embeds PHP 8.6.1; the GNU release bytes were downloaded and hashed for both architectures.
	"1.14.2": {
		"amd64": "24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540",
		"arm64": "424b9e13461be6e71a6d13851d3859e346c96c0d79d75e4509049ef164c3dd0d",
	},
}

// managedFrankenPHPByPHP maps opt-in embedded PHP releases to their pinned versioned FrankenPHP executable.
var managedFrankenPHPByPHP = map[string]string{
	"8.6": "1.14.2",
}

// FrankenPHPVersionedBinary is the path of the versioned, isolated executable for a FrankenPHP release.
func FrankenPHPVersionedBinary(version string) string {
	return FrankenPHPRoot + "/" + strings.TrimPrefix(version, "v") + "/frankenphp"
}

// FrankenPHPVersionedMarker is the version marker of a versioned executable.
func FrankenPHPVersionedMarker(version string) string {
	return FrankenPHPRoot + "/" + strings.TrimPrefix(version, "v") + "/version"
}

// FrankenPHPVersionedIni is the php.ini directory (PHPRC) of a versioned executable for an embedded PHP version.
func FrankenPHPVersionedIni(phpVersion string) string {
	return FrankenPHPIniRoot + "/" + phpVersion
}

// frankenPHPChecksum resolves the checksum to verify for shared edge releases. An explicit checksum from the control
// plane always wins; a managed release falls back to the agent's actual architecture. Anything else refuses to
// download unverified. Versioned opt-in executables use pinnedFrankenPHPChecksum instead.
func frankenPHPChecksum(version, arch, provided string) (string, error) {
	provided = strings.TrimSpace(provided)
	if provided != "" {
		return strings.ToLower(provided), nil
	}
	if sums, ok := managedFrankenPHPSHA256ByVersion[version]; ok {
		if sum, ok := sums[arch]; ok {
			return sum, nil
		}
		return "", &commands.PayloadError{Err: fmt.Errorf("no verified sha256 for FrankenPHP %s on %s", version, arch)}
	}
	return "", &commands.PayloadError{Err: fmt.Errorf("sha256 is required for FrankenPHP %s", version)}
}

// pinnedFrankenPHPChecksum requires the agent's pinned GNU release digest per architecture for versioned opt-in
// executables. A provided checksum must match the pin; a mismatch is refused before any download.
func pinnedFrankenPHPChecksum(version, arch, provided string) (string, error) {
	sums, ok := managedFrankenPHPSHA256ByVersion[version]
	if !ok {
		return "", &commands.PayloadError{Err: fmt.Errorf("no pinned sha256 for FrankenPHP %s", version)}
	}
	pinned, ok := sums[arch]
	if !ok {
		return "", &commands.PayloadError{Err: fmt.Errorf("no verified sha256 for FrankenPHP %s on %s", version, arch)}
	}
	if given := strings.ToLower(strings.TrimSpace(provided)); given != "" && given != pinned {
		return "", &commands.PayloadError{Err: fmt.Errorf("FrankenPHP %s provided sha256 %s does not match the pinned digest %s for %s", version, given, pinned, arch)}
	}
	return pinned, nil
}

func frankenArch(a string) (string, error) {
	switch a {
	case "amd64":
		return "x86_64", nil
	case "arm64":
		return "aarch64", nil
	}
	return "", fmt.Errorf("unsupported arch %s", a)
}

// FrankenPHPConfigure installs the static FrankenPHP binary, php.ini and (optionally) forest-edge.service.
// With p.PHPVersion set it installs a versioned, isolated executable for that embedded PHP release instead: the
// shared edge binary, its marker, php.ini and forest-edge.service are left untouched.
func (rt *Runtime) FrankenPHPConfigure(ctx context.Context, p FrankenPHPPayload, st commands.Stream) (any, error) {
	ver := strings.TrimPrefix(p.Version, "v")
	if !semver.MatchString(ver) {
		return nil, &commands.PayloadError{Err: fmt.Errorf("invalid version %q", p.Version)}
	}
	if p.PHPVersion != "" {
		return rt.frankenPHPConfigureVersioned(ctx, p, ver, st)
	}
	for phpVersion, managed := range managedFrankenPHPByPHP {
		if ver == managed {
			return nil, &commands.PayloadError{Err: fmt.Errorf("FrankenPHP %s embeds opt-in PHP %s and cannot be installed as the shared edge; set php_version=%q with as_edge=false for the versioned executable", ver, phpVersion, phpVersion)}
		}
	}
	arch, err := frankenArch(rt.d.Arch)
	if err != nil {
		return nil, err
	}
	sum, err := frankenPHPChecksum(ver, rt.d.Arch, p.SHA256)
	if err != nil {
		return nil, err
	}
	res := BinaryResult{Binary: FrankenPHPBinary}
	marker := []byte(ver + " " + sum + "\n")
	cur, _ := rt.d.FS.ReadFile(frankenMarker)
	binOK := rt.d.FS.Exists(FrankenPHPBinary) && string(cur) == string(marker)
	if binOK {
		if actual, err := system.FileSHA256(rt.d.FS.P(FrankenPHPBinary)); err != nil || actual != sum {
			binOK = false
		}
	}
	binChanged := false
	if !binOK {
		base := p.Mirror
		if base == "" {
			base = rt.d.FrankenPHPBase
		}
		// The glibc build (needs glibc >= 2.28): 1.13.2's musl build dies with SIGILL on CPUs without SHA-NI
		// (php/frankenphp#2743).
		url := fmt.Sprintf("%s/v%s/frankenphp-linux-%s-gnu", strings.TrimRight(base, "/"), ver, arch)
		fmt.Fprintf(st.Stdout(), "downloading %s\n", url)
		if _, err := rt.d.FS.Remove(frankenStaging); err != nil {
			return nil, err
		}
		defer func() { _, _ = rt.d.FS.Remove(frankenStaging) }()
		if _, _, err := Download(ctx, rt.d.HTTP, url, sum, rt.d.FS.P(frankenStaging), 0o755, nil); err != nil {
			return nil, err
		}
		// Validate the staged candidate as the edge runs it against the persisted config before swapping the binary:
		// a rejected build must leave the existing binary and version marker untouched.
		if err := ValidateEdgeConfig(ctx, rt.d.Runner, rt.d.FS, EdgeUnit{Binary: frankenStaging, User: rt.d.EdgeUser, FrankenPHP: true}); err != nil {
			return nil, fmt.Errorf("refusing FrankenPHP %s: %w", ver, err)
		}
		if err := os.Rename(rt.d.FS.P(frankenStaging), rt.d.FS.P(FrankenPHPBinary)); err != nil {
			return nil, err
		}
		if _, err := rt.d.FS.WriteFile(frankenMarker, marker, 0o644); err != nil {
			return nil, err
		}
		binChanged = true
	}
	iniChanged, err := rt.d.FS.WriteFile("/etc/frankenphp/php.ini", RenderINI(p.INI), 0o644)
	if err != nil {
		return nil, err
	}
	res.Changed = binChanged || iniChanged
	if p.AsEdge == nil || *p.AsEdge {
		c, err := EnsureEdgeUnit(ctx, rt.d.Runner, rt.d.FS, st, EdgeUnit{Binary: FrankenPHPBinary, User: rt.d.EdgeUser, FrankenPHP: true, Groups: p.EdgeGroups}, binChanged || iniChanged)
		if err != nil {
			return nil, err
		}
		res.Changed = res.Changed || c
	}
	return res, nil
}

// frankenPHPConfigureVersioned installs a versioned FrankenPHP executable for an opt-in embedded PHP release
// (PHP 8.6 -> FrankenPHP 1.14.2) under /opt/forest/frankenphp/<version>/frankenphp and its own php.ini directory
// under /etc/forest/frankenphp/<php_version>/. It never touches the shared edge binary or its unit.
func (rt *Runtime) frankenPHPConfigureVersioned(ctx context.Context, p FrankenPHPPayload, ver string, st commands.Stream) (any, error) {
	if p.AsEdge == nil || *p.AsEdge {
		return nil, &commands.PayloadError{Err: fmt.Errorf("a versioned FrankenPHP binary cannot be the edge; set as_edge=false")}
	}
	managed, ok := managedFrankenPHPByPHP[p.PHPVersion]
	if !ok {
		return nil, &commands.PayloadError{Err: fmt.Errorf("unsupported versioned FrankenPHP PHP version %q", p.PHPVersion)}
	}
	if ver != managed {
		return nil, &commands.PayloadError{Err: fmt.Errorf("PHP %s requires the pinned FrankenPHP %s binary, not %s", p.PHPVersion, managed, ver)}
	}
	arch, err := frankenArch(rt.d.Arch)
	if err != nil {
		return nil, err
	}
	sum, err := pinnedFrankenPHPChecksum(ver, rt.d.Arch, p.SHA256)
	if err != nil {
		return nil, err
	}
	dir := FrankenPHPRoot + "/" + ver
	bin := FrankenPHPVersionedBinary(ver)
	staging := bin + ".new"
	markerPath := FrankenPHPVersionedMarker(ver)
	res := BinaryResult{Binary: bin}
	marker := []byte(ver + " " + sum + "\n")
	cur, _ := rt.d.FS.ReadFile(markerPath)
	binOK := rt.d.FS.Exists(bin) && string(cur) == string(marker)
	if binOK {
		if actual, err := system.FileSHA256(rt.d.FS.P(bin)); err != nil || actual != sum {
			binOK = false
		}
	}
	binChanged := false
	if !binOK {
		base := p.Mirror
		if base == "" {
			base = rt.d.FrankenPHPBase
		}
		url := fmt.Sprintf("%s/v%s/frankenphp-linux-%s-gnu", strings.TrimRight(base, "/"), ver, arch)
		fmt.Fprintf(st.Stdout(), "downloading %s\n", url)
		if err := rt.d.FS.MkdirAll(dir, 0o755); err != nil {
			return nil, err
		}
		if _, err := rt.d.FS.Remove(staging); err != nil {
			return nil, err
		}
		defer func() { _, _ = rt.d.FS.Remove(staging) }()
		if _, _, err := Download(ctx, rt.d.HTTP, url, sum, rt.d.FS.P(staging), 0o755, nil); err != nil {
			return nil, err
		}
		// Validate the staged executable reports the pinned release and embeds the expected PHP before swapping it:
		// a rejected binary leaves any existing versioned install and marker untouched.
		vr, runErr := rt.d.Runner.Run(ctx, runner.Cmd{Name: rt.d.FS.P(staging), Args: []string{"version"}})
		if runErr != nil || vr.ExitCode != 0 {
			if runErr == nil {
				runErr = fmt.Errorf("exit status %d", vr.ExitCode)
			}
			return nil, fmt.Errorf("refusing FrankenPHP %s for PHP %s: staged binary did not report its version: %w", ver, p.PHPVersion, runErr)
		}
		gotVer, gotPHP := frankenStagedVersion(string(vr.Stdout))
		if gotVer != ver || !phpVersionMinorMatches(gotPHP, p.PHPVersion) {
			return nil, fmt.Errorf("refusing FrankenPHP %s for PHP %s: staged binary reports FrankenPHP %s PHP %s", ver, p.PHPVersion, gotVer, gotPHP)
		}
		if err := os.Rename(rt.d.FS.P(staging), rt.d.FS.P(bin)); err != nil {
			return nil, err
		}
		if _, err := rt.d.FS.WriteFile(markerPath, marker, 0o644); err != nil {
			return nil, err
		}
		binChanged = true
	}
	iniDir := FrankenPHPVersionedIni(p.PHPVersion)
	if err := rt.d.FS.MkdirAll(iniDir, 0o755); err != nil {
		return nil, err
	}
	iniChanged, err := rt.d.FS.WriteFile(iniDir+"/php.ini", RenderINI(p.INI), 0o644)
	if err != nil {
		return nil, err
	}
	res.Changed = binChanged || iniChanged
	return res, nil
}

// frankenStagedVersion parses "FrankenPHP v1.14.2 PHP 8.6.1 Caddy ...".
func frankenStagedVersion(out string) (version, php string) {
	fields := strings.Fields(out)
	for i, w := range fields {
		if version == "" && w == "FrankenPHP" && i+1 < len(fields) && strings.HasPrefix(fields[i+1], "v") {
			version = strings.TrimPrefix(fields[i+1], "v")
		}
		if php == "" && w == "PHP" && i+1 < len(fields) {
			php = strings.Trim(fields[i+1], ",;")
		}
	}
	return version, php
}

func phpVersionMinorMatches(full, minor string) bool {
	return full == minor || strings.HasPrefix(full, minor+".")
}

// EdgeUnit describes forest-edge.service.
type EdgeUnit struct {
	Binary     string // /usr/bin/caddy or /usr/local/bin/frankenphp
	User       string // default caddy
	FrankenPHP bool
	Groups     []string // SupplementaryGroups (site users' groups)
	// SkipValidate switches the binary without validating the config with it (a rollback to the binary that ran it).
	SkipValidate bool `json:"skip_validate,omitempty"`
	// Slice is forest.slice on the control-plane machine (set by EnsureEdgeUnit from local-edge.env): the edge serves
	// the sites' traffic (FrankenPHP runs their PHP), so it is capped with them, away from the panel.
	Slice string `json:"-"`
}

// RenderEdgeUnit renders the systemd unit.
func RenderEdgeUnit(u EdgeUnit) string {
	if u.User == "" {
		u.User = "caddy"
	}
	var env string
	if u.FrankenPHP {
		env = "Environment=PHPRC=/etc/frankenphp\n"
	}
	if len(u.Groups) > 0 {
		env += "SupplementaryGroups=" + strings.Join(u.Groups, " ") + "\n"
	}
	if u.Slice != "" {
		env += "Slice=" + u.Slice + "\n"
	}
	return fmt.Sprintf(`# Managed by Forest
[Unit]
Description=Forest edge (Caddy/FrankenPHP)
Documentation=https://caddyserver.com/docs/
After=network-online.target
Wants=network-online.target

[Service]
Type=notify
User=%[1]s
Group=%[1]s
Environment=XDG_DATA_HOME=/var/lib/caddy
Environment=XDG_CONFIG_HOME=/var/lib/caddy/.config
# DNS provider tokens (root only), referenced from the config as {env.FOREST_DNS_TOKEN_*}.
EnvironmentFile=-/etc/forest/caddy/edge.env
# The admin API's unix socket lives here (only the edge user and root can open it).
RuntimeDirectory=forest-edge
RuntimeDirectoryMode=0700
%[3]sExecStart=%[2]s run --environ --config %[4]s
ExecReload=%[2]s reload --config %[4]s --force
TimeoutStopSec=5s
LimitNOFILE=1048576
PrivateTmp=true
ProtectSystem=full
AmbientCapabilities=CAP_NET_ADMIN CAP_NET_BIND_SERVICE
Restart=on-failure
RestartSec=2s

[Install]
WantedBy=multi-user.target
`, u.User, u.Binary, env, EdgeBootstrap)
}

// mergeGroups unions the requested groups with those already on the unit, so a later call that does
// not know them (a standalone runtime.frankenphp.configure) never strips access a site relies on.
func mergeGroups(fs hostfs.FS, want []string) []string {
	set := map[string]bool{}
	for _, g := range want {
		set[g] = true
	}
	if b, err := fs.ReadFile(EdgeUnitPath); err == nil {
		for _, l := range strings.Split(string(b), "\n") {
			if v, ok := strings.CutPrefix(l, "SupplementaryGroups="); ok {
				for _, g := range strings.Fields(v) {
					set[g] = true
				}
			}
		}
	}
	out := make([]string, 0, len(set))
	for g := range set {
		out = append(out, g)
	}
	sort.Strings(out)
	return out
}

// BootstrapConfig is the admin-only Caddy config written when no config exists yet. The edge package
// overwrites the file with the full applied config on every edge.caddy.apply.
const BootstrapConfig = `{"admin":{"listen":"unix//run/forest-edge/admin.sock|0600"}}` + "\n"

// EnsureEdgeUnit converges forest-edge.service (unit, service user, bootstrap config, running state).
// restart forces a restart (e.g. new binary) when the unit itself is unchanged.
func EnsureEdgeUnit(ctx context.Context, r runner.Runner, fs hostfs.FS, st commands.Stream, u EdgeUnit, restart bool) (bool, error) {
	if u.User == "" {
		u.User = "caddy"
	}
	run := func(name string, args ...string) error {
		_, err := runner.Check(ctx, r, runner.Cmd{Name: name, Args: args, Stdout: st.Stdout(), Stderr: st.Stderr()})
		return err
	}
	changed := false
	ur, err := system.EnsureUser(ctx, r, fs, system.UserSpec{Name: u.User, System: true, Shell: "/usr/sbin/nologin", Home: "/var/lib/caddy"}, st)
	if err != nil {
		return false, err
	}
	changed = ur.Changed
	// Never overwrite: the edge package keeps the last applied full config here.
	if !fs.Exists(EdgeBootstrap) {
		if _, err := fs.WriteFile(EdgeBootstrap, []byte(BootstrapConfig), 0o644); err != nil {
			return false, err
		}
		changed = true
	}
	// The edge runs as its own user and reads /etc/forest/caddy: /etc/forest must be traversable (o+x), whatever
	// created it first (0700 on some installs).
	if fixed, err := hostfs.EnsureTraversable(fs, "/etc/forest"); err != nil {
		return false, err
	} else if fixed {
		changed = true
	}
	// A different binary must accept the config the edge loads at start, or the restart below would take every site
	// down (stock Caddy cannot load a config with rate_limit handlers, FrankenPHP's build lacks the module too).
	if cur, ok := CurrentEdgeUnit(fs); ok && cur.Binary != u.Binary && !u.SkipValidate {
		if err := ValidateEdgeConfig(ctx, r, fs, u); err != nil {
			return false, fmt.Errorf("%w from %s to %s: %v", errBinarySwitch, cur.Binary, u.Binary, err)
		}
	}
	u.Groups = mergeGroups(fs, u.Groups)
	local, err := localedge.Load(fs, localedge.Path)
	if err != nil {
		return false, err
	}
	u.Slice = local.Slice()
	// Only the unit file is written: drop-ins (forest-edge.service.d/, forest-ctl's) stay as they are.
	unitChanged, err := fs.WriteFile(EdgeUnitPath, []byte(RenderEdgeUnit(u)), 0o644)
	if err != nil {
		return false, err
	}
	if unitChanged {
		changed = true
		// The distro caddy.service (Caddyfile based) would fight for :80/:443.
		if res, err := r.Run(ctx, runner.Cmd{Name: "systemctl", Args: []string{"is-enabled", "--quiet", "caddy.service"}}); err == nil && res.ExitCode == 0 {
			if err := run("systemctl", "disable", "--now", "caddy.service"); err != nil {
				return false, err
			}
		}
		if err := run("systemctl", "daemon-reload"); err != nil {
			return false, err
		}
		if err := run("systemctl", "enable", "forest-edge.service"); err != nil {
			return false, err
		}
		return true, run("systemctl", "restart", "forest-edge.service")
	}
	res, err := r.Run(ctx, runner.Cmd{Name: "systemctl", Args: []string{"is-active", "--quiet", "forest-edge.service"}})
	if err != nil {
		return false, err
	}
	if res.ExitCode != 0 {
		return true, run("systemctl", "enable", "--now", "forest-edge.service")
	}
	if restart {
		return true, run("systemctl", "restart", "forest-edge.service")
	}
	return changed, nil
}
