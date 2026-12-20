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

func suryTestKey(t *testing.T) []byte {
	t.Helper()
	b, err := os.ReadFile("testdata/sury-php.gpg")
	if err != nil {
		t.Fatal(err)
	}
	if got := suryKeyHash(b); got != SuryKeySHA256 {
		t.Fatalf("test Sury key SHA-256 = %s, want %s", got, SuryKeySHA256)
	}
	return b
}

func suryKeyHash(b []byte) string {
	sum := sha256.Sum256(b)
	return hex.EncodeToString(sum[:])
}

// suryHarness fakes apt + gpg for an Ubuntu 26.04 host and serves the Sury key + PHP 8.6 candidates.
func suryHarness(t *testing.T, fingerprint string, fpmOffered bool) (*Runtime, *runnertest.Fake, string, map[string]bool, *string, *httptest.Server) {
	t.Helper()
	key := suryTestKey(t)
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
			w.Write(key)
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

func TestPHPInstallResolute85Then86UsesUbuntuArchiveAndPinnedSury(t *testing.T) {
	key := suryTestKey(t)
	installed := map[string]bool{}
	alt := "Status: auto\nValue: /usr/bin/php8.5\n"
	var ppaHits []string
	var suryHits []string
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
			if a == "php8.5-cli" {
				alt = "Status: auto\nValue: /usr/bin/php8.5\n"
			}
			if a == "php8.6-cli" {
				alt = "Status: manual\nValue: /usr/bin/php8.6\n" // Sury's postinst priority 86 would select 8.6
			}
		}
		return runner.Result{}, nil
	})
	f.On("apt-get update", runner.Result{})
	f.OnFunc("apt-cache policy", func(c runnertest.Call) (runner.Result, error) {
		pkg := c.Args[1]
		cand := "(none)"
		switch {
		case strings.HasPrefix(pkg, "php8.5-"):
			cand = "8.5.4-1+ubuntu26.04.1"
		case strings.HasPrefix(pkg, "php8.6-"):
			cand = "8.6.1-1+debsuryorg26.04.1+1"
		}
		return runner.Result{Stdout: []byte(pkg + ":\n  Installed: (none)\n  Candidate: " + cand + "\n")}, nil
	})
	f.OnFunc("apt-cache search", func(runnertest.Call) (runner.Result, error) {
		return runner.Result{Stdout: []byte("php8.5-cli - command-line interpreter for the PHP scripting language\n")}, nil
	})
	f.OnFunc("gpg --show-keys", func(runnertest.Call) (runner.Result, error) {
		return runner.Result{Stdout: []byte("pub:-:3072:1:B695BD4743:1552921080:::-:::scESCA:::::::\nfpr:::::::::" + SuryKeyFingerprint + ":\n")}, nil
	})
	f.OnFunc("update-alternatives --query", func(runnertest.Call) (runner.Result, error) {
		return runner.Result{Stdout: []byte(alt)}, nil
	})
	f.OnFunc("update-alternatives --set", func(c runnertest.Call) (runner.Result, error) {
		alt = "Status: manual\nValue: " + c.Args[len(c.Args)-1] + "\n"
		return runner.Result{}, nil
	})
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasPrefix(r.URL.Path, "/ondrej/php/ubuntu/"):
			ppaHits = append(ppaHits, r.URL.Path)
			if r.URL.Path == "/ondrej/php/ubuntu/dists/resolute/Release" || r.URL.Path == "/ondrej/php/ubuntu/dists/resolute/InRelease" {
				w.Write([]byte("Origin: LP-PPA-ondrej-php\n"))
				return
			}
			http.NotFound(w, r)
		case r.URL.Path == "/sury/apt.gpg":
			suryHits = append(suryHits, r.URL.Path)
			w.Write(key)
		default:
			http.NotFound(w, r)
		}
	}))
	t.Cleanup(srv.Close)
	rt, root, _ := setup(t, f, srv.Client())
	rt.d.OndrejPPAURL = srv.URL + "/ondrej/php/ubuntu"
	rt.d.SuryKeyURL = srv.URL + "/sury/apt.gpg"
	rt.d.SuryRepoURL = srv.URL + "/sury/php/"
	osRelease(t, root, "26.04", "resolute")

	off := false
	col1 := &commands.Collector{}
	st1 := commands.NewTestStream("c", col1)
	r, err := rt.PHPInstall(context.Background(), PHPInstallPayload{
		Version: "8.5", Extensions: []string{"intl", "mbstring"}, FPM: &off, CLIDefault: true,
	}, st1)
	if err != nil || !r.(PHPInstallResult).Changed {
		t.Fatal(r, err)
	}
	st1.Flush()
	for _, want := range []string{"php8.5-cli", "php8.5-common", "php8.5-intl", "php8.5-mbstring"} {
		if !installed[want] {
			t.Fatalf("%s not installed: %v", want, installed)
		}
	}
	if installed["php8.5-fpm"] || installed["software-properties-common"] || len(ppaHits) != 0 {
		t.Fatalf("clean Resolute 8.5 touched the PPA: installed=%v ppa=%v lines=%v", installed, ppaHits, f.Lines())
	}
	if f.Ran("add-apt-repository") || !f.Ran("apt-get update") ||
		strings.Contains(strings.Join(f.Lines(), "\n"), "php8.6") {
		t.Fatalf("clean Resolute 8.5 went outside Ubuntu's archive: %v", f.Lines())
	}
	for _, rel := range []string{"etc/apt/keyrings/sury-php.gpg", "etc/apt/sources.list.d/forest-sury-php.list", "etc/apt/preferences.d/forest-sury-php"} {
		if _, err := os.Stat(filepath.Join(root, rel)); err == nil {
			t.Fatalf("clean Resolute 8.5 configured Sury (%s)", rel)
		}
	}
	if out := col1.Output(""); !strings.Contains(out, "ppa:ondrej/php has no packages for ubuntu 26.04 (resolute); installing PHP from the distribution's archive") {
		t.Fatalf("output %q", out)
	}
	if alt != "Status: auto\nValue: /usr/bin/php8.5\n" {
		t.Fatalf("Ubuntu PHP 8.5 CLI alternative changed: %q", alt)
	}

	// A fresh save of the same fixture adds PHP 8.6 from narrow Sury; Ubuntu's 8.5 CLI stays installed and default.
	f.Reset()
	col2 := &commands.Collector{}
	st2 := commands.NewTestStream("c", col2)
	r, err = rt.PHPInstall(context.Background(), PHPInstallPayload{
		Version: "8.6", Extensions: []string{"mbstring", "redis"}, FPM: &off, CLIDefault: false,
	}, st2)
	if err != nil || !r.(PHPInstallResult).Changed {
		t.Fatal(r, err)
	}
	for _, want := range []string{"php8.6-cli", "php8.6-common", "php8.6-mbstring", "php8.6-redis"} {
		if !installed[want] {
			t.Fatalf("%s not installed: %v", want, installed)
		}
	}
	if installed["php8.6-fpm"] || installed["software-properties-common"] || len(ppaHits) != 0 || f.Ran("add-apt-repository") {
		t.Fatalf("Resolute 8.6 touched the PPA or installed FPM: installed=%v ppa=%v lines=%v", installed, ppaHits, f.Lines())
	}
	if len(suryHits) == 0 || !f.Ran("gpg --show-keys") {
		t.Fatalf("Sury key was not fetched/verified: %v", f.Lines())
	}
	installedKey, _ := os.ReadFile(filepath.Join(root, "etc/apt/keyrings/sury-php.gpg"))
	if got := suryKeyHash(installedKey); got != SuryKeySHA256 {
		t.Fatalf("keyring SHA-256 = %s, want %s", got, SuryKeySHA256)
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
	if strings.Contains(string(prefs), "php8.5") {
		t.Fatalf("Sury preferences must not allow PHP 8.5:\n%s", prefs)
	}
	lines := f.Lines()
	setAt, installAt := -1, -1
	for i, line := range lines {
		if line == "update-alternatives --set php /usr/bin/php8.5" && setAt == -1 {
			setAt = i
		}
		if strings.HasPrefix(line, "apt-get install ") && strings.Contains(line, "php8.6-cli") && installAt == -1 {
			installAt = i
		}
	}
	if setAt == -1 || installAt == -1 || setAt > installAt {
		t.Fatalf("PHP 8.5 alternative was not locked before the 8.6 apt install: %v", lines)
	}
	installLine := lines[installAt]
	if !strings.Contains(installLine, "--no-remove") || !strings.Contains(installLine, "--no-install-recommends") ||
		strings.Contains(installLine, "php8.5-") {
		t.Fatalf("8.6 install line unsafe or tries to change 8.5: %s", installLine)
	}
	if alt != "Status: manual\nValue: /usr/bin/php8.5\n" {
		t.Fatalf("PHP 8.5 alternative was not restored after 8.6: %q", alt)
	}
}

func TestPHPInstall86ResolutePreservesUserManagedPPA(t *testing.T) {
	rt, f, root, installed, _, _ := suryHarness(t, SuryKeyFingerprint, true)
	ppaSrv, hits := ppaServer(t, "resolute")
	rt.d.OndrejPPAURL = ppaSrv.URL + "/ondrej/php/ubuntu"
	mk(t, root, "/etc/apt/sources.list.d")
	userPPA := filepath.Join(root, "etc/apt/sources.list.d/user-ondrej.list")
	content := "# user-managed\ndeb https://ppa.launchpadcontent.net/ondrej/php/ubuntu resolute main\n"
	os.WriteFile(userPPA, []byte(content), 0o644)
	off := false
	if _, err := rt.PHPInstall(context.Background(), PHPInstallPayload{Version: "8.6", Extensions: []string{"mbstring"}, FPM: &off}, commands.NewTestStream("c", &commands.Collector{})); err != nil {
		t.Fatal(err)
	}
	if len(*hits) != 0 || f.Ran("add-apt-repository") || !installed["php8.6-cli"] || !installed["php8.6-mbstring"] {
		t.Fatalf("PPA was touched (%v) or PHP 8.6 was not installed: %v", *hits, f.Lines())
	}
	if got, err := os.ReadFile(userPPA); err != nil || string(got) != content {
		t.Fatalf("user-managed PPA changed: %v %q", err, got)
	}
	if _, err := os.Stat(userPPA + ".disabled-by-forest"); err == nil {
		t.Fatal("user-managed PPA was disabled")
	}
	if source, err := os.ReadFile(filepath.Join(root, "etc/apt/sources.list.d/forest-sury-php.list")); err != nil || !strings.Contains(string(source), "packages.sury.org") && !strings.Contains(string(source), "/sury/php resolute main") {
		t.Fatalf("Sury source not configured beside user PPA: %v %q", err, source)
	}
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
	installedKey, _ := os.ReadFile(filepath.Join(root, "etc/apt/keyrings/sury-php.gpg"))
	if got := suryKeyHash(installedKey); got != SuryKeySHA256 {
		t.Fatalf("keyring SHA-256 = %s, want %s", got, SuryKeySHA256)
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

func TestSuryKeyOutputRequiresExactlyOneMatchingPrimaryKey(t *testing.T) {
	pub := "pub:-:3072:1:B695BD4743:1552921080:::-:::scESCA:::::::\n"
	good := pub + "fpr:::::::::" + SuryKeyFingerprint + ":\nsub:-:3072:1:B695BD4743:1552921080::::::e::::::\nfpr:::::::::0000000000000000000000000000000000000000:\n"
	if err := verifySuryKeyOutput(good); err != nil {
		t.Fatalf("valid single-primary key rejected: %v", err)
	}
	for name, out := range map[string]string{
		"wrong fingerprint": pub + "fpr:::::::::0000000000000000000000000000000000000000:\n",
		"extra primary key": good + pub + "fpr:::::::::1111111111111111111111111111111111111111:\n",
		"no primary key":    "fpr:::::::::" + SuryKeyFingerprint + ":\n",
	} {
		if err := verifySuryKeyOutput(out); err == nil || !strings.Contains(err.Error(), SuryKeyFingerprint) {
			t.Errorf("%s: accepted or wrong error: %v", name, err)
		}
	}
}

func TestEnsureSuryRepoRejectsMismatchedAndExtraKeyrings(t *testing.T) {
	key := suryTestKey(t)
	extra := append(append([]byte{}, key...), key...)
	rt, f, root, _, _, srv := suryHarness(t, SuryKeyFingerprint, true)
	st := commands.NewTestStream("c", &commands.Collector{})
	keyring := filepath.Join(root, "etc/apt/keyrings/sury-php.gpg")

	// A download whose complete bytes (extra key included) do not match the pinned SHA-256 is refused before
	// installing the keyring or exposing anything to apt.
	badSrv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.Write(extra) }))
	t.Cleanup(badSrv.Close)
	rt.d.HTTP = badSrv.Client()
	rt.d.SuryKeyURL = badSrv.URL + "/sury/apt.gpg"
	if changed, err := rt.ensureSuryRepo(context.Background(), "resolute", st); err == nil || changed || !strings.Contains(err.Error(), "pinned SHA-256") {
		t.Fatalf("mismatched downloaded key: changed=%v err=%v", changed, err)
	}
	for _, rel := range []string{"etc/apt/keyrings/sury-php.gpg", "etc/apt/keyrings/sury-php.gpg.new", "etc/apt/sources.list.d/forest-sury-php.list", "etc/apt/preferences.d/forest-sury-php"} {
		if _, err := os.Stat(filepath.Join(root, rel)); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("%s written despite a mismatched download: %v", rel, err)
		}
	}
	if f.Ran("apt-get") || f.Ran("gpg") {
		t.Fatalf("apt/gpg mutated for a mismatched download: %v", f.Lines())
	}

	// A pre-existing mismatched keyring (or one containing an extra key) is never trusted or modified.
	mk(t, root, "/etc/apt/keyrings")
	if err := os.WriteFile(keyring, extra, 0o644); err != nil {
		t.Fatal(err)
	}
	f.Reset()
	if changed, err := rt.ensureSuryRepo(context.Background(), "resolute", st); err == nil || changed || !strings.Contains(err.Error(), "existing repository keyring") {
		t.Fatalf("mismatched existing key: changed=%v err=%v", changed, err)
	}
	if got, _ := os.ReadFile(keyring); string(got) != string(extra) {
		t.Fatal("mismatched existing keyring was modified")
	}
	if f.Ran("apt-get") || f.Ran("gpg") || f.Ran("systemctl") {
		t.Fatalf("commands ran for a mismatched existing key: %v", f.Lines())
	}
	for _, rel := range []string{"etc/apt/sources.list.d/forest-sury-php.list", "etc/apt/preferences.d/forest-sury-php"} {
		if _, err := os.Stat(filepath.Join(root, rel)); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("%s written despite a mismatched existing key: %v", rel, err)
		}
	}

	// With the exact pinned key on disk, replay validates it again (no download/gpg), and a later extra-key tamper
	// fails closed without rewriting the key or repository files.
	if err := os.WriteFile(keyring, key, 0o644); err != nil {
		t.Fatal(err)
	}
	rt.d.HTTP = srv.Client()
	rt.d.SuryKeyURL = srv.URL + "/sury/apt.gpg"
	f.Reset()
	if changed, err := rt.ensureSuryRepo(context.Background(), "resolute", st); err != nil || !changed {
		t.Fatalf("valid existing key first run: changed=%v err=%v", changed, err)
	}
	if f.Ran("apt-get") || f.Ran("gpg") {
		t.Fatalf("valid existing key triggered download/gpg: %v", f.Lines())
	}
	sourceBefore, _ := os.ReadFile(filepath.Join(root, "etc/apt/sources.list.d/forest-sury-php.list"))
	prefsBefore, _ := os.ReadFile(filepath.Join(root, "etc/apt/preferences.d/forest-sury-php"))
	f.Reset()
	if changed, err := rt.ensureSuryRepo(context.Background(), "resolute", st); err != nil || changed {
		t.Fatalf("valid existing key replay: changed=%v err=%v", changed, err)
	}
	if f.Ran("apt-get") || f.Ran("gpg") {
		t.Fatalf("valid existing key replay triggered download/gpg: %v", f.Lines())
	}
	if err := os.WriteFile(keyring, extra, 0o644); err != nil {
		t.Fatal(err)
	}
	f.Reset()
	if changed, err := rt.ensureSuryRepo(context.Background(), "resolute", st); err == nil || changed || !strings.Contains(err.Error(), "existing repository keyring") {
		t.Fatalf("tampered replay key: changed=%v err=%v", changed, err)
	}
	if got, _ := os.ReadFile(keyring); string(got) != string(extra) {
		t.Fatal("tampered replay keyring was modified")
	}
	sourceAfter, _ := os.ReadFile(filepath.Join(root, "etc/apt/sources.list.d/forest-sury-php.list"))
	prefsAfter, _ := os.ReadFile(filepath.Join(root, "etc/apt/preferences.d/forest-sury-php"))
	if string(sourceAfter) != string(sourceBefore) || string(prefsAfter) != string(prefsBefore) {
		t.Fatal("failed replay changed repository files")
	}
	if f.Ran("apt-get") || f.Ran("gpg") {
		t.Fatalf("tampered replay triggered apt/gpg: %v", f.Lines())
	}
}

func TestEnsureSuryRepoWritesPreferencesBeforeSource(t *testing.T) {
	key := suryTestKey(t)

	// Failure to write the source after writing preferences leaves the pins on disk and no source exposed.
	rt, f, root, _, _, _ := suryHarness(t, SuryKeyFingerprint, true)
	keyring := filepath.Join(root, "etc/apt/keyrings/sury-php.gpg")
	mk(t, root, "/etc/apt/keyrings")
	if err := os.WriteFile(keyring, key, 0o644); err != nil {
		t.Fatal(err)
	}
	mk(t, root, "/etc/apt/sources.list.d/forest-sury-php.list") // directory blocks the atomic rename
	if changed, err := rt.ensureSuryRepo(context.Background(), "resolute", commands.NewTestStream("c", &commands.Collector{})); err == nil || !changed {
		t.Fatalf("source write failure: changed=%v err=%v", changed, err)
	}
	prefs, err := os.ReadFile(filepath.Join(root, "etc/apt/preferences.d/forest-sury-php"))
	if err != nil || !strings.Contains(string(prefs), "Pin: origin packages.sury.org") || !strings.Contains(string(prefs), "Pin-Priority: -1") {
		t.Fatalf("preferences were not written before the failed source: %v %q", err, prefs)
	}
	if fi, err := os.Stat(filepath.Join(root, "etc/apt/sources.list.d/forest-sury-php.list")); err != nil || !fi.IsDir() {
		t.Fatalf("source path was unexpectedly replaced: %v %v", fi, err)
	}
	if f.Ran("apt-get") || f.Ran("gpg") {
		t.Fatalf("unexpected apt/gpg for valid existing key: %v", f.Lines())
	}

	// Failure to write preferences must fail before the source is created.
	rt2, f2, root2, _, _, _ := suryHarness(t, SuryKeyFingerprint, true)
	mk(t, root2, "/etc/apt/keyrings")
	if err := os.WriteFile(filepath.Join(root2, "etc/apt/keyrings/sury-php.gpg"), key, 0o644); err != nil {
		t.Fatal(err)
	}
	mk(t, root2, "/etc/apt/preferences.d/forest-sury-php")
	if changed, err := rt2.ensureSuryRepo(context.Background(), "resolute", commands.NewTestStream("c", &commands.Collector{})); err == nil || changed {
		t.Fatalf("preferences write failure: changed=%v err=%v", changed, err)
	}
	if _, err := os.Stat(filepath.Join(root2, "etc/apt/sources.list.d/forest-sury-php.list")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("source exposed after preferences failure: %v", err)
	}
	if f2.Ran("apt-get") || f2.Ran("gpg") {
		t.Fatalf("unexpected apt/gpg for valid existing key: %v", f2.Lines())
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
	overrideManagedFrankenPHPSum(t, "1.14.2", "amd64", hex.EncodeToString(sum[:]))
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
