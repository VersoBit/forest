package runtime

import (
	"context"
	"errors"
	"fmt"
	"os"
	"strings"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/hostfs"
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
	// SuryKeySHA256 is the exact SHA-256 of both packages.sury.org/php/apt.gpg and the keyring shipped in the
	// official deb.sury.org archive. Every keyring byte is validated, including an already-installed keyring.
	SuryKeySHA256 = "b486fd5488185c4c46467960fa69c53d5085fec492cf76b9eaf3db33561c9d7c"
)

// suryPreferences pins Sury to opt-in PHP 8.6 packages and the exact support packages they require (php-common and
// libpcre2-8-0), denying every other package from packages.sury.org. PHP 8.5 and older keep their existing sources.
func suryPreferences(codename string) string {
	return fmt.Sprintf(`# Managed by Forest — Sury provides opt-in PHP 8.6 only; PHP 8.5 and older stay on their existing sources.
Package: php8.6-* php-common libpcre2-8-0
Pin: release o=deb.sury.org,n=%s
Pin-Priority: 700

Package: *
Pin: origin packages.sury.org
Pin-Priority: -1
`, codename)
}

func verifySuryKeyOutput(out string) error {
	pubCount := 0
	primaryFPR := ""
	needFPR := false
	for _, line := range strings.Split(out, "\n") {
		f := strings.Split(line, ":")
		if len(f) == 0 {
			continue
		}
		switch f[0] {
		case "pub":
			pubCount++
			needFPR = pubCount == 1
		case "fpr":
			if needFPR && len(f) > 9 {
				primaryFPR = strings.TrimSpace(f[9])
				needFPR = false
			}
		}
	}
	if pubCount != 1 || primaryFPR != SuryKeyFingerprint {
		return fmt.Errorf("sury: repository key must contain exactly one primary key with fingerprint %s (found %d primary keys, first fingerprint %q)", SuryKeyFingerprint, pubCount, primaryFPR)
	}
	return nil
}

// EnsureSuryRepo adds the authenticated Sury PHP repository with origin pinning for Ubuntu 26.04. Returns whether
// any file changed; callers run apt-get update afterwards.
func (rt *Runtime) ensureSuryRepo(ctx context.Context, codename string, st commands.Stream) (bool, error) {
	if rt.d.Arch != "amd64" && rt.d.Arch != "arm64" {
		return false, fmt.Errorf("PHP 8.6 from Sury is not available on architecture %s", rt.d.Arch)
	}
	source := fmt.Sprintf("# Managed by Forest — opt-in PHP 8.6 from Sury; PHP 8.5 and older stay on their existing sources.\ndeb [signed-by=%s] %s %s main\n",
		SuryKeyring, strings.TrimRight(rt.d.SuryRepoURL, "/"), codename)
	prefs := suryPreferences(codename)
	changed := false

	keyBytes, err := rt.d.FS.ReadFile(SuryKeyring)
	switch {
	case err == nil:
		if got := hostfs.SHA256(keyBytes); got != SuryKeySHA256 {
			return false, fmt.Errorf("sury: existing repository keyring %s has SHA-256 %s, expected the pinned SHA-256 %s", SuryKeyring, got, SuryKeySHA256)
		}
	case errors.Is(err, os.ErrNotExist):
		apt := system.AptFor(rt.d.Runner, rt.d.FS, st)
		if _, err := apt.Ensure(ctx, []string{"gpg", "ca-certificates"}, true); err != nil {
			return false, err
		}
		if err := rt.d.FS.MkdirAll("/etc/apt/keyrings", 0o755); err != nil {
			return false, err
		}
		tmp := SuryKeyring + ".new"
		cleanupTmp := func() { _, _ = rt.d.FS.Remove(tmp) }
		if _, _, err := Download(ctx, rt.d.HTTP, rt.d.SuryKeyURL, "", rt.d.FS.P(tmp), 0o644, nil); err != nil {
			cleanupTmp()
			return false, fmt.Errorf("sury: repository key: %w", err)
		}
		tmpBytes, err := rt.d.FS.ReadFile(tmp)
		if err != nil {
			cleanupTmp()
			return false, fmt.Errorf("sury: reading the repository key: %w", err)
		}
		if got := hostfs.SHA256(tmpBytes); got != SuryKeySHA256 {
			cleanupTmp()
			return false, fmt.Errorf("sury: repository key SHA-256 %s does not match the pinned SHA-256 %s", got, SuryKeySHA256)
		}
		res, err := runner.Check(ctx, rt.d.Runner, runner.Cmd{Name: "gpg", Args: []string{"--show-keys", "--with-colons", "--with-fingerprint", rt.d.FS.P(tmp)}})
		if err != nil {
			cleanupTmp()
			return false, fmt.Errorf("sury: reading the repository key: %w", err)
		}
		if err := verifySuryKeyOutput(string(res.Stdout)); err != nil {
			cleanupTmp()
			return false, err
		}
		if err := os.Rename(rt.d.FS.P(tmp), rt.d.FS.P(SuryKeyring)); err != nil {
			cleanupTmp()
			return false, err
		}
		changed = true
	default:
		return false, fmt.Errorf("sury: reading existing repository keyring %s: %w", SuryKeyring, err)
	}

	// Never expose the source before the pins are on disk; a failure here must not leave an unpinned repository.
	c, err := rt.d.FS.WriteFile(SuryPreferences, []byte(prefs), 0o644)
	if err != nil {
		return changed, err
	}
	changed = changed || c
	c, err = rt.d.FS.WriteFile(SurySources, []byte(source), 0o644)
	if err != nil {
		return changed, err
	}
	changed = changed || c
	return changed, nil
}
