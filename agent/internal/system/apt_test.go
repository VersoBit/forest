package system

import (
	"bytes"
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

const (
	ondrejNoRelease = "E: The repository 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu resolute Release' does not have a Release file.\nN: Updating from such a repository can't be done securely, and is therefore disabled by default.\n"
	dockerNoRelease = "E: The repository 'https://download.docker.com/linux/ubuntu resolute Release' does not have a Release file.\n"
)

func aptSources(t *testing.T, files map[string]string) hostfs.FS {
	t.Helper()
	root := t.TempDir()
	for p, c := range files {
		full := filepath.Join(root, p)
		os.MkdirAll(filepath.Dir(full), 0o755)
		if err := os.WriteFile(full, []byte(c), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	return hostfs.FS{Root: root}
}

// IncidentOndrejSource is the file add-apt-repository wrote on the Ubuntu 26.04 test server (deb822, inline key
// shortened).
const incidentOndrejSource = `Types: deb
URIs: https://ppa.launchpadcontent.net/ondrej/php/ubuntu/
Suites: resolute
Components: main
Signed-By: -----BEGIN PGP PUBLIC KEY BLOCK-----
 .
 mQINBGYo0HwBEADH5bRxXTAJnAZ0LyYHVyvW2pJ3gXzJ+WI7yVTPbpvZfbI8qdjW
 =l3Ov
 -----END PGP PUBLIC KEY BLOCK-----
`

func TestAptUpdateDisablesAnOndrejSourceWithoutARelease(t *testing.T) {
	fs := aptSources(t, map[string]string{
		"/etc/apt/sources.list.d/ondrej-ubuntu-php-resolute.sources": incidentOndrejSource,
		"/etc/apt/sources.list.d/ubuntu.sources":                     "Types: deb\nURIs: http://archive.ubuntu.com/ubuntu/\nSuites: resolute\n",
	})
	runs := 0
	f := (&runnertest.Fake{}).OnFunc("apt-get update", func(runnertest.Call) (runner.Result, error) {
		runs++
		if fs.Exists("/etc/apt/sources.list.d/ondrej-ubuntu-php-resolute.sources") {
			return runner.Result{ExitCode: 100, Stderr: []byte(ondrejNoRelease)}, nil
		}
		return runner.Result{}, nil
	})
	var stderr bytes.Buffer
	a := Apt{R: f, FS: fs, Stderr: &stderr}
	if err := a.Update(context.Background()); err != nil {
		t.Fatal(err)
	}
	if runs != 2 {
		t.Fatalf("apt-get update ran %d times, want 2", runs)
	}
	if !fs.Exists("/etc/apt/sources.list.d/ondrej-ubuntu-php-resolute.sources.disabled-by-forest") || !fs.Exists("/etc/apt/sources.list.d/ubuntu.sources") {
		t.Fatal("ondrej source not disabled (or another one touched)")
	}
	if !strings.Contains(stderr.String(), "warning: https://ppa.launchpadcontent.net/ondrej/php/ubuntu has no release for this distribution; disabled /etc/apt/sources.list.d/ondrej-ubuntu-php-resolute.sources") {
		t.Fatalf("warning %q", stderr.String())
	}
	// apt reads only *.list and *.sources in sources.list.d: the renamed file is no source any more.
	if got := a.sourceFiles("https://ppa.launchpadcontent.net/ondrej/php/ubuntu"); len(got) != 0 {
		t.Fatalf("still a source: %v", got)
	}
	disabled := "ondrej-ubuntu-php-resolute.sources" + DisabledSuffix
	if strings.HasSuffix(disabled, ".list") || strings.HasSuffix(disabled, ".sources") {
		t.Fatal("apt would still read " + disabled)
	}
	if b, _ := fs.ReadFile(AptSourcesDir + "/" + disabled); string(b) != incidentOndrejSource {
		t.Fatal("content must be kept for the operator")
	}
}

func TestSourceURIsOfTheIncidentFile(t *testing.T) {
	if got := sourceURIs(incidentOndrejSource); len(got) != 1 || got[0] != "https://ppa.launchpadcontent.net/ondrej/php/ubuntu/" {
		t.Fatalf("%v", got)
	}
}

func TestAptUpdateNamesTheBrokenSourceFile(t *testing.T) {
	fs := aptSources(t, map[string]string{
		"/etc/apt/sources.list.d/docker.list": "deb [arch=amd64 signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu resolute stable\n",
	})
	runs := 0
	f := (&runnertest.Fake{}).OnFunc("apt-get update", func(runnertest.Call) (runner.Result, error) {
		runs++
		return runner.Result{ExitCode: 100, Stderr: []byte(dockerNoRelease)}, nil
	})
	err := Apt{R: f, FS: fs}.Update(context.Background())
	var re *RepoError
	if !errors.As(err, &re) || runs != 1 {
		t.Fatalf("%v (%d runs)", err, runs)
	}
	want := "apt-get update failed: repository https://download.docker.com/linux/ubuntu (/etc/apt/sources.list.d/docker.list) breaks apt-get update: The repository 'https://download.docker.com/linux/ubuntu resolute Release' does not have a Release file.; fix or remove that source file and retry"
	if err.Error() != want {
		t.Fatalf("got  %s\nwant %s", err, want)
	}
	var ee *runner.ExitError
	if !errors.As(err, &ee) || ee.Code != 100 {
		t.Fatal("the apt-get error must stay reachable")
	}
	if !fs.Exists("/etc/apt/sources.list.d/docker.list") {
		t.Fatal("only ondrej sources are disabled")
	}
}

func TestAptUpdateOndrejInSourcesListIsReportedNotRenamed(t *testing.T) {
	fs := aptSources(t, map[string]string{"/etc/apt/sources.list": "deb https://ppa.launchpadcontent.net/ondrej/php/ubuntu resolute main\n"})
	f := (&runnertest.Fake{}).On("apt-get update", runner.Result{ExitCode: 100, Stderr: []byte(ondrejNoRelease)})
	err := Apt{R: f, FS: fs}.Update(context.Background())
	if err == nil || !strings.Contains(err.Error(), "(/etc/apt/sources.list)") || !fs.Exists("/etc/apt/sources.list") {
		t.Fatalf("%v", err)
	}
}

func TestAptUpdateOtherFailuresPassThrough(t *testing.T) {
	f := (&runnertest.Fake{}).On("apt-get update", runner.Result{ExitCode: 100, Stderr: []byte("E: Could not get lock /var/lib/apt/lists/lock\n")})
	err := Apt{R: f, FS: aptSources(t, nil)}.Update(context.Background())
	var re *RepoError
	if err == nil || errors.As(err, &re) || !strings.Contains(err.Error(), "Could not get lock") {
		t.Fatalf("%v", err)
	}
}

func TestAptCandidate(t *testing.T) {
	f := (&runnertest.Fake{}).
		On("apt-cache policy php8.5-cli", runner.Result{Stdout: []byte("php8.5-cli:\n  Installed: (none)\n  Candidate: 8.5.0-1ubuntu1\n")}).
		On("apt-cache policy php8.4-cli", runner.Result{Stdout: []byte("php8.4-cli:\n  Installed: (none)\n  Candidate: (none)\n")})
	a := Apt{R: f}
	if v, _ := a.Candidate(context.Background(), "php8.5-cli"); v != "8.5.0-1ubuntu1" {
		t.Fatal(v)
	}
	for _, p := range []string{"php8.4-cli", "php7.0-cli"} {
		if v, _ := a.Candidate(context.Background(), p); v != "" {
			t.Fatalf("%s: %q", p, v)
		}
	}
}

// An install killed half way (a command timeout) leaves dpkg interrupted: the next install finishes it first.
func TestAptInstallFinishesAnInterruptedDpkgRun(t *testing.T) {
	interrupted := true
	f := &runnertest.Fake{}
	f.OnFunc("apt-get install", func(runnertest.Call) (runner.Result, error) {
		if interrupted {
			return runner.Result{ExitCode: 100, Stderr: []byte("E: dpkg was interrupted, you must manually run 'dpkg --configure -a' to correct the problem.\n")}, nil
		}
		return runner.Result{}, nil
	})
	f.OnFunc("dpkg --configure -a", func(runnertest.Call) (runner.Result, error) { interrupted = false; return runner.Result{}, nil })
	if err := (Apt{R: f, FS: aptSources(t, nil)}).InstallRaw(context.Background(), []string{"wireguard-tools"}); err != nil {
		t.Fatal(err)
	}
	if l := f.Lines(); len(l) != 3 || !strings.HasPrefix(l[1], "dpkg --configure -a") || !strings.HasPrefix(l[2], "apt-get install") {
		t.Fatal(l)
	}

	// Other failures are not retried, and a failing dpkg --configure -a is reported.
	g := (&runnertest.Fake{}).On("apt-get install", runner.Result{ExitCode: 100, Stderr: []byte("E: Unable to locate package nope\n")})
	if err := (Apt{R: g, FS: aptSources(t, nil)}).InstallRaw(context.Background(), []string{"nope"}); err == nil || len(g.Lines()) != 1 {
		t.Fatal(err, g.Lines())
	}
	h := (&runnertest.Fake{}).On("apt-get install", runner.Result{ExitCode: 100, Stderr: []byte("E: dpkg was interrupted, you must manually run 'dpkg --configure -a' to correct the problem.\n")}).
		On("dpkg --configure -a", runner.Result{ExitCode: 1})
	if err := (Apt{R: h, FS: aptSources(t, nil)}).InstallRaw(context.Background(), []string{"x"}); err == nil || !strings.Contains(err.Error(), "dpkg --configure -a") {
		t.Fatal(err)
	}
}
