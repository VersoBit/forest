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
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

// suryHarness fakes apt + gpg for an Ubuntu 26.04 host and serves the Sury key + PHP 8.6 candidates.
func suryHarness(t *testing.T, fingerprint string, fpmOffered bool) (*Runtime, *runnertest.Fake, string, map[string]bool, *string, *httptest.Server) {
	t.Helper()
	installed := map[string]bool{"gpg": true, "ca-certificates": true}
	alt := "Status: auto\nValue: /usr/bin/php8.5\n"
	f := &runnertest.Fake{}
	f.OnFunc("dpkg-query", func(c runnertest.Call) (runner.Result, error) {
		var b strings.Builder
		for _, a := range c.Args[2:] {
			if installed[a] {
				b.WriteString(a + "\tinstalled\t1\n")
			}
		}
		return runner.Result{ExitCode: 1, Stdout: []byte(b.String())}, nil
	})
	f.OnFunc("apt-get install", func(c runnertest.Call) (runner.Result, error) {
		for _, a := range c.Args {
			if strings.HasPrefix(a, "-") || a == "install" {
				continue
			}
			installed[a] = true
			if a == "php8.6-cli" {
				alt = "Status: manual\nValue: /usr/bin/php8.6\n" // Sury's postinst priority 86 would silently select it
			}
		}
		return runner.Result{}, nil
	})
	f.On("apt-get update", runner.Result{})
	f.OnFunc("apt-cache policy", func(c runnertest.Call) (runner.Result, error) {
		pkg := c.Args[1]
		cand := "(none)"
		if pkg == "php8.6-cli" || (fpmOffered && pkg == "php8.6-fpm") {
			cand = "8.6.1-1+debsuryorg26.04.1+1"
		}
		return runner.Result{Stdout: []byte(pkg + ":\n  Installed: (none)\n  Candidate: " + cand + "\n")}, nil
	})
	f.OnFunc("gpg --show-keys", func(runnertest.Call) (runner.Result, error) {
		return runner.Result{Stdout: []byte("pub:-:3072:1:B695BD4743:1552921080:::-:::scESCA:::::::\nfpr:::::::::" + fingerprint + ":\n")}, nil
	})
	f.OnFunc("update-alternatives --query", func(runnertest.Call) (runner.Result, error) {
		return runner.Result{Stdout: []byte(alt)}, nil
	})
	f.OnFunc("update-alternatives --set", func(c runnertest.Call) (runner.Result, error) {
		alt = "Status: manual\nValue: " + c.Args[len(c.Args)-1] + "\n"
		return runner.Result{}, nil
	})
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/sury/apt.gpg" {
			w.Write([]byte("-----BEGIN PGP PUBLIC KEY BLOCK-----\nsury\n-----END PGP PUBLIC KEY BLOCK-----\n"))
			return
		}
		http.NotFound(w, r)
	}))
	t.Cleanup(srv.Close)
	rt, root, _ := setup(t, f, srv.Client())
	rt.d.SuryKeyURL = srv.URL + "/sury/apt.gpg"
	rt.d.SuryRepoURL = srv.URL + "/sury/php/"
	osRelease(t, root, "26.04", "resolute")
	return rt, f, root, installed, &alt, srv
}

func TestPHPInstall86UsesAuthenticatedPinnedSuryAndProtects85(t *testing.T) {
	rt, f, root, installed, _, _ := suryHarness(t, SuryKeyFingerprint, true)
	off := false
	st := commands.NewTestStream("c", &commands.Collector{})
	p := PHPInstallPayload{Version: "8.6", Extensions: []string{"mbstring", "redis", "igbinary", "pgsql", "gd"}, FPM: &off, CLIDefault: false}

	r, err := rt.PHPInstall(context.Background(), p, st)
	if err != nil || !r.(PHPInstallResult).Changed {
		t.Fatal(r, err)
	}
	for _, want := range []string{"php8.6-cli", "php8.6-common", "php8.6-mbstring", "php8.6-redis", "php8.6-igbinary", "php8.6-pgsql", "php8.6-gd"} {
		if !installed[want] {
			t.Fatalf("%s not installed: %v", want, installed)
		}
	}
	if installed["php8.6-fpm"] || installed["php8.5-cli"] {
		t.Fatalf("unexpected packages installed: %v", installed)
	}
	if f.Ran("add-apt-repository") {
		t.Fatalf("the empty Ondrej Resolute PPA must not be used: %v", f.Lines())
	}
	if !f.Ran("apt-get update") || !f.Ran("gpg --show-keys --with-colons --with-fingerprint") {
		t.Fatalf("missing update/key verification: %v", f.Lines())
	}
	// The existing PHP 8.5 CLI alternative is locked before apt (so auto mode cannot select 8.6) and restored after.
	lines := f.Lines()
	setAt, installAt := -1, -1
	for i, line := range lines {
		if line == "update-alternatives --set php /usr/bin/php8.5" && setAt == -1 {
			setAt = i
		}
		if strings.HasPrefix(line, "apt-get install ") && installAt == -1 {
			installAt = i
		}
	}
	if setAt == -1 || installAt == -1 || setAt > installAt {
		t.Fatalf("PHP 8.5 alternative was not locked before apt: %v", lines)
	}
	installLine := lines[installAt]
	if !strings.Contains(installLine, "--no-remove") || !strings.Contains(installLine, "--no-install-recommends") {
		t.Fatalf("apt install did not disable removals/recommends: %s", installLine)
	}
	key, _ := os.ReadFile(filepath.Join(root, "etc/apt/keyrings/sury-php.gpg"))
	if !strings.Contains(string(key), "sury") {
		t.Fatalf("keyring: %q", key)
	}
	source, _ := os.ReadFile(filepath.Join(root, "etc/apt/sources.list.d/forest-sury-php.list"))
	if !strings.Contains(string(source), "signed-by=/etc/apt/keyrings/sury-php.gpg") || !strings.Contains(string(source), "/sury/php resolute main") {
		t.Fatalf("source: %q", source)
	}
	prefs, _ := os.ReadFile(filepath.Join(root, "etc/apt/preferences.d/forest-sury-php"))
	for _, want := range []string{
		"Package: php8.6-* php-common libpcre2-8-0", "Pin: release o=deb.sury.org,n=resolute", "Pin-Priority: 700",
		"Package: *", "Pin: origin packages.sury.org", "Pin-Priority: -1",
	} {
		if !strings.Contains(string(prefs), want) {
			t.Fatalf("preferences missing %q:\n%s", want, prefs)
		}
	}
	// An opt-in install on a FrankenPHP server must omit FPM packages too.
	if strings.Contains(strings.Join(f.Lines(), "\n"), "php8.6-fpm") {
		t.Fatalf("FPM packages requested when fpm=false: %v", f.Lines())
	}
}

func TestPHPInstall86RejectsWrongSuryKeyBeforeConfiguringApt(t *testing.T) {
	rt, f, root, installed, _, _ := suryHarness(t, "0000000000000000000000000000000000000000", true)
	off := false
	_, err := rt.PHPInstall(context.Background(), PHPInstallPayload{Version: "8.6", FPM: &off}, commands.NewTestStream("c", &commands.Collector{}))
	if err == nil || !strings.Contains(err.Error(), SuryKeyFingerprint) {
		t.Fatalf("wrong key accepted: %v", err)
	}
	if f.Ran("apt-get install") || f.Ran("apt-get update") {
		t.Fatalf("apt mutated with an unverified key: %v", f.Lines())
	}
	for _, rel := range []string{"etc/apt/keyrings/sury-php.gpg", "etc/apt/sources.list.d/forest-sury-php.list", "etc/apt/preferences.d/forest-sury-php"} {
		if _, err := os.Stat(filepath.Join(root, rel)); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("%s written despite wrong key: %v", rel, err)
		}
	}
	if len(installed) > 0 && (installed["php8.6-cli"] || installed["php8.6-mbstring"]) {
		t.Fatalf("PHP packages installed with wrong key: %v", installed)
	}
}

func TestPHPInstall86AddsFPMOnlyWhenOffered(t *testing.T) {
	rt, f, _, installed, _, _ := suryHarness(t, SuryKeyFingerprint, false)
	_, err := rt.PHPInstall(context.Background(), PHPInstallPayload{Version: "8.6", Extensions: []string{"intl"}}, commands.NewTestStream("c", &commands.Collector{}))
	if err == nil || !strings.Contains(err.Error(), "FPM packages are not offered") {
		t.Fatalf("missing FPM package accepted: %v", err)
	}
	if f.Ran("apt-get install") || installed["php8.6-cli"] || installed["php8.6-intl"] {
		t.Fatalf("installed despite unavailable FPM package: %v", f.Lines())
	}
	// On a FrankenPHP server (fpm=false) the same host installs PHP 8.6 CLI and extensions without FPM.
	off := false
	if _, err := rt.PHPInstall(context.Background(), PHPInstallPayload{Version: "8.6", Extensions: []string{"intl"}, FPM: &off}, commands.NewTestStream("c", &commands.Collector{})); err != nil {
		t.Fatal(err)
	}
	if !installed["php8.6-cli"] || !installed["php8.6-intl"] || installed["php8.6-fpm"] {
		t.Fatalf("installed: %v", installed)
	}
}

func TestPHPInstall86InstallsVersionedFrankenPHPAndKeepsEdge(t *testing.T) {
	bin := []byte("versioned-frankenphp-binary")
	sum := sha256.Sum256(bin)
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/gh/v1.14.2/frankenphp-linux-x86_64-gnu" {
			w.Write(bin)
			return
		}
		http.NotFound(w, r)
	}))
	defer srv.Close()
	installed := map[string]bool{"php8.6-cli": true, "php8.6-common": true, "php8.6-mbstring": true}
	f := &runnertest.Fake{}
	f.OnFunc("dpkg-query", func(c runnertest.Call) (runner.Result, error) {
		var b strings.Builder
		for _, a := range c.Args[2:] {
			if installed[a] {
				b.WriteString(a + "\tinstalled\t1\n")
			}
		}
		return runner.Result{ExitCode: 1, Stdout: []byte(b.String())}, nil
	})
	rt, root, st := setup(t, f, srv.Client())
	oldBin, oldMarker := frankenInstall(t, root)
	staging := root + FrankenPHPVersionedBinary("1.14.2") + ".new"
	f.On(staging+" version", runner.Result{Stdout: []byte("FrankenPHP v1.14.2 PHP 8.6.1 Caddy v2.11.9\n")})
	off := false
	r, err := rt.PHPInstall(context.Background(), PHPInstallPayload{
		Version: "8.6", Extensions: []string{"mbstring"}, FPM: &off,
		FrankenPHP: &PHPFrankenPHPInstall{Version: "1.14.2", SHA256: hex.EncodeToString(sum[:]), Mirror: srv.URL + "/gh", INI: map[string]any{"memory_limit": "256M"}},
	}, st)
	if err != nil || !r.(PHPInstallResult).Changed {
		t.Fatal(r, err)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "opt/forest/frankenphp/1.14.2/frankenphp")); string(got) != string(bin) {
		t.Fatalf("versioned binary: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "usr/local/bin/frankenphp")); string(got) != string(oldBin) {
		t.Fatalf("shared edge binary changed: %q", got)
	}
	if got, _ := os.ReadFile(filepath.Join(root, "etc/forest/frankenphp.version")); string(got) != string(oldMarker) {
		t.Fatalf("shared edge marker changed: %q", got)
	}
	if f.Ran("systemctl") {
		t.Fatalf("shared edge touched: %v", f.Lines())
	}
	// Only PHP 8.6 accepts a versioned FrankenPHP descriptor.
	if _, err := rt.PHPInstall(context.Background(), PHPInstallPayload{Version: "8.5", FPM: &off, FrankenPHP: &PHPFrankenPHPInstall{Version: "1.14.2"}}, st); err == nil || !commands.IsPayloadError(err) {
		t.Fatalf("frankenphp descriptor accepted for 8.5: %v", err)
	}
}

func TestPHPPackagesIncludesFPMOnlyWhenRequested(t *testing.T) {
	without := strings.Join(PHPPackages("8.6", []string{"mbstring", "redis", "igbinary"}, false), " ")
	with := strings.Join(PHPPackages("8.6", []string{"mbstring", "redis", "igbinary"}, true), " ")
	if strings.Contains(without, "php8.6-fpm") || !strings.Contains(without, "php8.6-cli") || !strings.Contains(without, "php8.6-redis") {
		t.Fatalf("fpm=false packages: %s", without)
	}
	if !strings.Contains(with, "php8.6-fpm") {
		t.Fatalf("fpm=true packages: %s", with)
	}
}

func TestPHPConfigure86UpdatesVersionedFrankenPHPIni(t *testing.T) {
	f := &runnertest.Fake{}
	rt, root, st := setup(t, f, nil)
	mk(t, root, "/etc/php/8.6/cli")
	mk(t, root, "/etc/forest/frankenphp/8.6")
	p := PHPConfigurePayload{Version: "8.6", INI: map[string]any{"memory_limit": "512M", "opcache.enable": true}}
	r, err := rt.PHPConfigure(context.Background(), p, st)
	if err != nil || !r.(FilesResult).Changed || len(r.(FilesResult).Files) != 2 {
		t.Fatal(r, err)
	}
	for _, rel := range []string{"etc/php/8.6/cli/conf.d/99-forest.ini", "etc/forest/frankenphp/8.6/php.ini"} {
		b, err := os.ReadFile(filepath.Join(root, rel))
		if err != nil || !strings.Contains(string(b), "memory_limit = 512M") {
			t.Fatalf("%s: %v %q", rel, err, b)
		}
	}
}
