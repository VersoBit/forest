package runtime

import (
	"context"
	"fmt"
	"os"
	"strings"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/system"
)

// Sury's maintained PHP repository (packages.sury.org/php) for Ubuntu 26.04 "resolute", where ppa:ondrej/php
// publishes no packages. Only PHP 8.6 is opted into and installed from it: the origin is pinned so PHP 8.5 and older
// keep coming from their existing sources and an upgrade can never replace them.
const (
	SuryKeyring     = "/etc/apt/keyrings/sury-php.gpg"
	SurySources     = "/etc/apt/sources.list.d/forest-sury-php.list"
	SuryPreferences = "/etc/apt/preferences.d/forest-sury-php"

	// SuryKeyFingerprint is DEB.SURY.ORG Automatic Signing Key <deb@sury.org>.
	SuryKeyFingerprint = "15058500A0235D97F5D10063B188E2B695BD4743"
)

// suryPreferences pins Sury to opt-in PHP 8.6 packages only (and php-common, which php8.6-common requires) and
// prevents every other Sury PHP package from being installed or replacing an existing PHP 8.5 or older installation.
// Sury's required support libraries (e.g. libpcre2-8-0, libgd3) stay available at normal priority.
func suryPreferences() string {
	return `# Managed by Forest — Sury provides opt-in PHP 8.6 only; PHP 8.5 and older stay on their existing sources.
Package: php8.6-*
Pin: release o=deb.sury.org
Pin-Priority: 700

Package: php-common
Pin: release o=deb.sury.org
Pin-Priority: 700

Package: php php-* php7.* php8.0-* php8.1-* php8.2-* php8.3-* php8.4-* php8.5-*
Pin: release o=deb.sury.org
Pin-Priority: -10
`
}

// EnsureSuryRepo adds the authenticated Sury PHP repository with origin pinning for Ubuntu 26.04. Returns whether
// any file changed; callers run apt-get update afterwards.
func (rt *Runtime) ensureSuryRepo(ctx context.Context, codename string, st commands.Stream) (bool, error) {
	if rt.d.Arch != "amd64" && rt.d.Arch != "arm64" {
		return false, fmt.Errorf("PHP 8.6 from Sury is not available on architecture %s", rt.d.Arch)
	}
	source := fmt.Sprintf("# Managed by Forest — opt-in PHP 8.6 from Sury; PHP 8.5 and older stay on their existing sources.\ndeb [signed-by=%s] %s %s main\n",
		SuryKeyring, strings.TrimRight(rt.d.SuryRepoURL, "/"), codename)
	prefs := suryPreferences()
	changed := false

	keyOK := rt.d.FS.Exists(SuryKeyring)
	if !keyOK {
		apt := system.AptFor(rt.d.Runner, rt.d.FS, st)
		if _, err := apt.Ensure(ctx, []string{"gpg", "ca-certificates"}, true); err != nil {
			return false, err
		}
		if err := rt.d.FS.MkdirAll("/etc/apt/keyrings", 0o755); err != nil {
			return false, err
		}
		tmp := SuryKeyring + ".new"
		if _, _, err := Download(ctx, rt.d.HTTP, rt.d.SuryKeyURL, "", rt.d.FS.P(tmp), 0o644, nil); err != nil {
			return false, fmt.Errorf("sury: repository key: %w", err)
		}
		res, err := runner.Check(ctx, rt.d.Runner, runner.Cmd{Name: "gpg", Args: []string{"--show-keys", "--with-colons", "--with-fingerprint", rt.d.FS.P(tmp)}})
		if err != nil {
			_, _ = rt.d.FS.Remove(tmp)
			return false, fmt.Errorf("sury: reading the repository key: %w", err)
		}
		if !strings.Contains(string(res.Stdout), "fpr:::::::::"+SuryKeyFingerprint+":") {
			_, _ = rt.d.FS.Remove(tmp)
			return false, fmt.Errorf("sury: the repository key is not Sury's (fingerprint %s expected)", SuryKeyFingerprint)
		}
		if err := os.Rename(rt.d.FS.P(tmp), rt.d.FS.P(SuryKeyring)); err != nil {
			return false, err
		}
		changed = true
	}

	for path, content := range map[string]string{SurySources: source, SuryPreferences: prefs} {
		c, err := rt.d.FS.WriteFile(path, []byte(content), 0o644)
		if err != nil {
			return changed, err
		}
		changed = changed || c
	}
	return changed, nil
}
