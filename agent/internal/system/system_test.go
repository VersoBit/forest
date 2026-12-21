package system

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
	"sync/atomic"
	"testing"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func newSys(t *testing.T, f *runnertest.Fake) (*System, string, commands.Stream, *commands.Collector) {
	root := t.TempDir()
	col := &commands.Collector{}
	return New(Deps{Runner: f, FS: hostfs.FS{Root: root}, AgentVersion: "v1.0.0"}), root, commands.NewTestStream("c1", col), col
}

func TestExecStreamsAndExitCode(t *testing.T) {
	f := (&runnertest.Fake{}).OnFunc("/bin/bash -c", func(c runnertest.Call) (runner.Result, error) {
		if c.Stdin != "in" || c.User != "shop" || c.Dir != "/tmp" {
			t.Errorf("bad call %+v", c)
		}
		return runner.Result{ExitCode: 3, Stdout: []byte("hello\n")}, nil
	})
	s, _, st, col := newSys(t, f)
	in := "in"
	res, err := s.Exec(context.Background(), ExecPayload{Script: "echo hello", User: "shop", Cwd: "/tmp", Stdin: &in, Env: map[string]string{"A": "1"}}, st)
	var ee *commands.ExitError
	if !errors.As(err, &ee) || ee.Code != 3 || res.(ExecResult).ExitCode != 3 {
		t.Fatalf("err=%v res=%v", err, res)
	}
	st.(interface{ Flush() }).Flush()
	if col.Output("stdout") != "hello\n" {
		t.Fatalf("output %q", col.Output(""))
	}
	if got := f.Calls()[0].Env; len(got) != 1 || got[0] != "A=1" {
		t.Fatalf("env %v", got)
	}
}

func TestWriteFileIdempotent(t *testing.T) {
	s, root, st, _ := newSys(t, &runnertest.Fake{})
	p := WriteFilePayload{Path: "/etc/app/x.conf", Content: "aGVsbG8=", Encoding: "base64", Mode: "0600"}
	r1, err := s.WriteFile(context.Background(), p, st)
	if err != nil || !r1.(WriteFileResult).Changed {
		t.Fatal(r1, err)
	}
	b, _ := os.ReadFile(filepath.Join(root, "etc/app/x.conf"))
	fi, _ := os.Stat(filepath.Join(root, "etc/app/x.conf"))
	if string(b) != "hello" || fi.Mode().Perm() != 0o600 {
		t.Fatal(string(b), fi.Mode())
	}
	r2, _ := s.WriteFile(context.Background(), p, st)
	if r2.(WriteFileResult).Changed {
		t.Fatal("second write changed")
	}
	p.State = "absent"
	r3, _ := s.WriteFile(context.Background(), p, st)
	r4, _ := s.WriteFile(context.Background(), p, st)
	if !r3.(WriteFileResult).Changed || r4.(WriteFileResult).Changed {
		t.Fatal("absent")
	}
}

func dpkgFake(installed map[string]string) *runnertest.Fake {
	return (&runnertest.Fake{}).OnFunc("dpkg-query", func(c runnertest.Call) (runner.Result, error) {
		var out strings.Builder
		for _, a := range c.Args[2:] {
			if v, ok := installed[a]; ok {
				out.WriteString(a + "\tinstalled\t" + v + "\n")
			}
		}
		return runner.Result{ExitCode: 1, Stdout: []byte(out.String())}, nil
	})
}

func TestPackageInstall(t *testing.T) {
	inst := map[string]string{"curl": "8.5"}
	f := dpkgFake(inst)
	f.OnFunc("apt-get install", func(c runnertest.Call) (runner.Result, error) {
		if !contains(c.Env, "DEBIAN_FRONTEND=noninteractive") {
			t.Error("no noninteractive env")
		}
		for _, a := range c.Args {
			if !strings.HasPrefix(a, "-") && a != "install" && !strings.Contains(a, "=") {
				inst[a] = "1"
			}
		}
		return runner.Result{}, nil
	})
	s, _, st, _ := newSys(t, f)
	r, err := s.PackageInstall(context.Background(), PackagePayload{Packages: []string{"curl", "git"}}, st)
	if err != nil {
		t.Fatal(err)
	}
	pr := r.(PackageResult)
	if !pr.Changed || len(pr.Installed) != 1 || pr.Installed[0] != "git" || !f.Ran("apt-get update") {
		t.Fatalf("%+v %v", pr, f.Lines())
	}
	f.Reset()
	r, _ = s.PackageInstall(context.Background(), PackagePayload{Packages: []string{"curl", "git"}}, st)
	if r.(PackageResult).Changed || f.Ran("apt-get") {
		t.Fatalf("not idempotent: %v", f.Lines())
	}
	f.Reset()
	r, _ = s.PackageInstall(context.Background(), PackagePayload{Packages: []string{"git", "nope"}, State: "absent"}, st)
	if rr := r.(PackageResult); !rr.Changed || len(rr.Removed) != 1 || rr.Removed[0] != "git" || !f.Ran("apt-get remove -y") {
		t.Fatalf("%+v %v", rr, f.Lines())
	}
}

func TestPackageLatest(t *testing.T) {
	f := dpkgFake(map[string]string{"nginx": "1.0", "curl": "8.5"})
	f.On("apt-cache policy", runner.Result{Stdout: []byte("nginx:\n  Installed: 1.0\n  Candidate: 1.1\n  Version table:\ncurl:\n  Installed: 8.5\n  Candidate: 8.5\n")})
	s, _, st, _ := newSys(t, f)
	r, err := s.PackageInstall(context.Background(), PackagePayload{Packages: []string{"nginx", "curl"}, State: "latest"}, st)
	if err != nil {
		t.Fatal(err)
	}
	if rr := r.(PackageResult); len(rr.Installed) != 1 || rr.Installed[0] != "nginx" {
		t.Fatalf("%+v", rr)
	}
}

func contains(l []string, s string) bool {
	for _, x := range l {
		if x == s {
			return true
		}
	}
	return false
}

func TestUserNeverInDockerGroup(t *testing.T) {
	f := &runnertest.Fake{}
	f.On("getent passwd forest", runner.Result{Stdout: []byte("forest:x:1000:1000::/home/forest:/bin/bash\n")})
	f.On("id -nG forest", runner.Result{Stdout: []byte("forest www-data docker\n")})
	s, root, st, _ := newSys(t, f)
	os.MkdirAll(filepath.Join(root, "home/forest"), 0o755)

	// Asking for docker is refused outright.
	if _, err := EnsureUser(context.Background(), f, s.d.FS, UserSpec{Name: "forest", Groups: []string{"www-data", "docker"}}, st); err == nil {
		t.Fatal("docker group accepted")
	}
	// A user an earlier build put in docker leaves it.
	r, err := EnsureUser(context.Background(), f, s.d.FS, UserSpec{Name: "forest", Groups: []string{"www-data"}}, st)
	if err != nil || !r.Changed || !f.Ran("gpasswd --delete forest docker") {
		t.Fatal(r, err, f.Lines())
	}
}

func TestUserCreate(t *testing.T) {
	var exists atomic.Bool
	f := &runnertest.Fake{}
	f.OnFunc("getent passwd shop", func(runnertest.Call) (runner.Result, error) {
		if !exists.Load() {
			return runner.Result{ExitCode: 2}, nil
		}
		return runner.Result{Stdout: []byte("shop:x:1001:1001::/home/shop:/bin/bash\n")}, nil
	})
	f.On("getent group", runner.Result{ExitCode: 0})
	f.OnFunc("useradd", func(runnertest.Call) (runner.Result, error) { exists.Store(true); return runner.Result{}, nil })
	f.On("id -nG shop", runner.Result{Stdout: []byte("shop www-data\n")})
	s, root, st, _ := newSys(t, f)
	os.MkdirAll(filepath.Join(root, "home/shop"), 0o755)
	p := UserSpec{Name: "shop", Groups: []string{"www-data"}, Sudo: "nopasswd", Isolated: true}
	r, err := EnsureUser(context.Background(), f, s.d.FS, p, st)
	if err != nil || !r.Changed || r.UID != 1001 {
		t.Fatal(r, err)
	}
	if !f.Ran("useradd --create-home --user-group --shell /bin/bash --groups www-data shop") || !f.Ran("visudo -cf") {
		t.Fatal(f.Lines())
	}
	b, _ := os.ReadFile(filepath.Join(root, "etc/sudoers.d/forest-shop"))
	if !strings.Contains(string(b), "shop ALL=(ALL:ALL) NOPASSWD:ALL") {
		t.Fatal(string(b))
	}
	if fi, _ := os.Stat(filepath.Join(root, "home/shop")); fi.Mode().Perm() != 0o750 {
		t.Fatal(fi.Mode())
	}
	f.Reset()
	r, err = EnsureUser(context.Background(), f, s.d.FS, p, st)
	if err != nil || r.Changed || f.Ran("useradd") || f.Ran("usermod") || f.Ran("visudo") {
		t.Fatal(r, err, f.Lines())
	}
	// sudo none removes the file
	p.Sudo = "none"
	r, _ = EnsureUser(context.Background(), f, s.d.FS, p, st)
	if !r.Changed || s.d.FS.Exists("/etc/sudoers.d/forest-shop") {
		t.Fatal("sudoers not removed")
	}
}

func TestSSHKeySync(t *testing.T) {
	f := (&runnertest.Fake{}).On("getent passwd deploy", runner.Result{Stdout: []byte("deploy:x:1000:1000::/home/deploy:/bin/bash\n")})
	s, root, st, _ := newSys(t, f)
	keys := []SSHKey{{ID: "k1", PublicKey: "ssh-ed25519 AAAAC3Nza laptop"}}
	r, err := s.SSHKeySync(context.Background(), SSHKeyPayload{User: "deploy", Keys: keys}, st)
	if err != nil || !r.(SSHKeyResult).Changed || r.(SSHKeyResult).Count != 1 {
		t.Fatal(r, err)
	}
	file := filepath.Join(root, "home/deploy/.ssh/authorized_keys")
	b, _ := os.ReadFile(file)
	if !strings.Contains(string(b), "ssh-ed25519 AAAAC3Nza forest:k1\n") {
		t.Fatal(string(b))
	}
	if fi, _ := os.Stat(file); fi.Mode().Perm() != 0o600 {
		t.Fatal(fi.Mode())
	}
	r, _ = s.SSHKeySync(context.Background(), SSHKeyPayload{User: "deploy", Keys: keys}, st)
	if r.(SSHKeyResult).Changed {
		t.Fatal("not idempotent")
	}
	// managed block mode preserves foreign keys
	os.WriteFile(file, []byte("ssh-rsa FOREIGN me\n"), 0o600)
	no := false
	s.SSHKeySync(context.Background(), SSHKeyPayload{User: "deploy", Keys: keys, Exclusive: &no}, st)
	s.SSHKeySync(context.Background(), SSHKeyPayload{User: "deploy", Keys: append(keys, SSHKey{ID: "k2", PublicKey: "ssh-ed25519 BBBB"}), Exclusive: &no}, st)
	b, _ = os.ReadFile(file)
	if !strings.HasPrefix(string(b), "ssh-rsa FOREIGN me\n# BEGIN forest-managed\n") || strings.Count(string(b), blockBegin) != 1 || !strings.Contains(string(b), "forest:k2") {
		t.Fatal(string(b))
	}
}

func upgradeServer(t *testing.T, body []byte) (*httptest.Server, string) {
	sum := sha256.Sum256(body)
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.Write(body) }))
	t.Cleanup(srv.Close)
	return srv, hex.EncodeToString(sum[:])
}

func TestUpgradeAgent(t *testing.T) {
	newBin := []byte("#!new-binary")
	srv, sum := upgradeServer(t, newBin)
	dir := t.TempDir()
	bin := filepath.Join(dir, "forest-agent")
	os.WriteFile(bin, []byte("old"), 0o755)
	restarted := make(chan struct{}, 2)
	run := (&runnertest.Fake{}).On(bin+".new version", runner.Result{Stdout: []byte("v1.1.0\n")})
	running := "old-running-sum"
	s := New(Deps{Runner: run, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", RunningSHA256: func() string { return running },
		RestartDelay: time.Millisecond, Restart: func() error { restarted <- struct{}{}; return nil },
		AcquireHandoff: func() (func(), error) { return func() {}, nil }})
	st := commands.NewTestStream("c", &commands.Collector{})
	// sha mismatch is rejected and leaves the binary untouched
	if _, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: strings.Repeat("0", 64)}, st); err == nil || !strings.Contains(err.Error(), "sha256") {
		t.Fatalf("expected a checksum mismatch, got %v", err)
	}
	if b, _ := os.ReadFile(bin); string(b) != "old" {
		t.Fatal("binary modified")
	}
	if _, err := os.Stat(bin + ".new"); !os.IsNotExist(err) {
		t.Fatal("mismatching download left behind")
	}
	p := UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}
	r, err := s.UpgradeAgent(context.Background(), p, st)
	if err != nil || !r.(UpgradeResult).Changed || r.(UpgradeResult).Version != "v1.1.0" || r.(UpgradeResult).PreviousVersion != "v1.0.0" {
		t.Fatal(r, err)
	}
	if !run.Ran(bin + ".new version") {
		t.Fatal("the new binary was not pre-flighted")
	}
	if b, _ := os.ReadFile(bin); string(b) != string(newBin) {
		t.Fatal("not replaced")
	}
	if b, _ := os.ReadFile(bin + ".prev"); string(b) != "old" {
		t.Fatal("no backup")
	}
	select {
	case <-restarted:
	case <-time.After(2 * time.Second):
		t.Fatal("no restart")
	}
	// Installed but the process is still the old build (restart lost): restart again, nothing downloaded.
	r, _ = s.UpgradeAgent(context.Background(), p, st)
	if !r.(UpgradeResult).Changed {
		t.Fatal("a pending restart should be reported as a change")
	}
	select {
	case <-restarted:
	case <-time.After(2 * time.Second):
		t.Fatal("no restart for the installed-but-not-running build")
	}
	running = sum
	r, _ = s.UpgradeAgent(context.Background(), p, st)
	if r.(UpgradeResult).Changed {
		t.Fatal("not idempotent")
	}
	if _, _, err := Download(context.Background(), nil, "http://x", "", filepath.Join(dir, "y"), 0o644, nil); err == nil {
		t.Fatal("http allowed")
	}
}

func TestUpgradeAgentKeepsWorkingBinaryWhenTheNewOneDoesNotRun(t *testing.T) {
	srv, sum := upgradeServer(t, []byte("wrong-arch"))
	dir := t.TempDir()
	bin := filepath.Join(dir, "forest-agent")
	os.WriteFile(bin, []byte("old"), 0o755)
	run := (&runnertest.Fake{}).On(bin+".new version", runner.Result{ExitCode: 126, Stderr: []byte("exec format error")})
	restarted := false
	released := 0
	s := New(Deps{Runner: run, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", Restart: func() error { restarted = true; return nil },
		AcquireHandoff: func() (func(), error) { return func() { released++ }, nil }})
	_, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, commands.NewTestStream("c", &commands.Collector{}))
	if err == nil || !strings.Contains(err.Error(), "does not run") {
		t.Fatalf("err = %v", err)
	}
	if b, _ := os.ReadFile(bin); string(b) != "old" {
		t.Fatal("working binary replaced")
	}
	if _, err := os.Stat(bin + ".new"); !os.IsNotExist(err) {
		t.Fatal("broken download left behind")
	}
	if released != 1 {
		t.Fatalf("handoff released %d times after a failed upgrade, want 1", released)
	}
	time.Sleep(10 * time.Millisecond)
	if restarted {
		t.Fatal("restarted after a failed upgrade")
	}
}

func TestUpgradeAgentReplacesASymlinkedBinary(t *testing.T) {
	srv, sum := upgradeServer(t, []byte("new"))
	dir := t.TempDir()
	target := filepath.Join(dir, "ro", "forest-agent-linux-amd64")
	os.MkdirAll(filepath.Dir(target), 0o755)
	os.WriteFile(target, []byte("old"), 0o755)
	bin := filepath.Join(dir, "forest-agent")
	os.Symlink(target, bin)
	s := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "dev",
		AcquireHandoff: func() (func(), error) { t.Error("handoff acquired for a staged-only upgrade"); return func() {}, nil },
		Restart:        func() error { t.Error("restart scheduled for a staged-only upgrade"); return nil }})
	if _, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum, Restart: new(bool)}, commands.NewTestStream("c", &commands.Collector{})); err != nil {
		t.Fatal(err)
	}
	if li, _ := os.Lstat(bin); li.Mode()&os.ModeSymlink != 0 {
		t.Fatal("still a symlink")
	}
	if b, _ := os.ReadFile(bin); string(b) != "new" {
		t.Fatal("not replaced")
	}
	if b, _ := os.ReadFile(target); string(b) != "old" {
		t.Fatal("symlink target modified")
	}
	if b, _ := os.ReadFile(bin + ".prev"); string(b) != "old" {
		t.Fatal("no backup")
	}
}

func upgradeServerCounting(t *testing.T, body []byte) (*httptest.Server, string, *atomic.Int32) {
	t.Helper()
	var hits atomic.Int32
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits.Add(1)
		w.Write(body)
	}))
	t.Cleanup(srv.Close)
	sum := sha256.Sum256(body)
	return srv, hex.EncodeToString(sum[:]), &hits
}

func TestUpgradeAgentRequiresHandoffBeforeDownload(t *testing.T) {
	newBin := []byte("#!new-binary")
	srv, sum, hits := upgradeServerCounting(t, newBin)
	dir := t.TempDir()
	bin := filepath.Join(dir, "forest-agent")
	os.WriteFile(bin, []byte("old"), 0o755)
	restart := func() error { t.Error("restart after a refused upgrade"); return nil }
	st := commands.NewTestStream("c", &commands.Collector{})

	// Default restart (nil) and an explicit true both need a handoff reservation before anything is fetched.
	explicitTrue := true
	for _, payload := range []UpgradePayload{
		{Version: "v1.1.0", URL: srv.URL, SHA256: sum},
		{Version: "v1.1.0", URL: srv.URL, SHA256: sum, Restart: &explicitTrue},
	} {
		s := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", Restart: restart})
		if _, err := s.UpgradeAgent(context.Background(), payload, st); err == nil || !strings.Contains(err.Error(), "handoff") {
			t.Fatalf("without AcquireHandoff: %v", err)
		}
	}
	// A denied reservation (supervised programs present) also stops before the download.
	s := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", Restart: restart,
		AcquireHandoff: func() (func(), error) { return nil, errors.New("supervised programs present") }})
	if _, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st); err == nil || !strings.Contains(err.Error(), "supervised programs present") {
		t.Fatalf("refused handoff: %v", err)
	}
	if hits.Load() != 0 {
		t.Fatalf("downloaded %d times before the handoff was granted", hits.Load())
	}
	if b, _ := os.ReadFile(bin); string(b) != "old" {
		t.Fatal("binary touched before the handoff was granted")
	}
	if _, err := os.Stat(bin + ".new"); !os.IsNotExist(err) {
		t.Fatal("partial download left behind")
	}
	// Stage-only (restart: false) needs neither a callback nor a reservation.
	s = New(Deps{Runner: (&runnertest.Fake{}).On(bin+".new version", runner.Result{Stdout: []byte("v1.1.0\n")}), HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0"})
	if _, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum, Restart: new(bool)}, st); err != nil {
		t.Fatalf("stage-only upgrade: %v", err)
	}
	if hits.Load() != 1 {
		t.Fatalf("stage-only downloaded %d times, want 1", hits.Load())
	}
}

func TestUpgradeAgentRejectsNilHandoffRelease(t *testing.T) {
	newBin := []byte("#!new-binary")
	srv, sum, hits := upgradeServerCounting(t, newBin)
	dir := t.TempDir()
	bin := filepath.Join(dir, "forest-agent")
	os.WriteFile(bin, []byte("old"), 0o755)
	var restarted atomic.Bool
	st := commands.NewTestStream("c", &commands.Collector{})
	s := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0",
		RestartDelay:   time.Millisecond,
		Restart:        func() error { restarted.Store(true); return nil },
		AcquireHandoff: func() (func(), error) { return nil, nil }})
	if _, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st); err == nil || !strings.Contains(err.Error(), "handoff reservation") {
		t.Fatalf("nil release: %v", err)
	}
	if hits.Load() != 0 {
		t.Fatalf("downloaded %d times despite nil handoff release", hits.Load())
	}
	if b, _ := os.ReadFile(bin); string(b) != "old" {
		t.Fatal("binary replaced despite nil handoff release")
	}
	if _, err := os.Stat(bin + ".new"); !os.IsNotExist(err) {
		t.Fatal("download left behind despite nil handoff release")
	}
	if _, err := os.Stat(bin + ".prev"); !os.IsNotExist(err) {
		t.Fatal("previous binary written despite nil handoff release")
	}

	// A staged binary restart also refuses to schedule anything without a release.
	os.WriteFile(bin, newBin, 0o755)
	running := "old-running-sum"
	staged := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0",
		RunningSHA256:  func() string { return running },
		RestartDelay:   time.Millisecond,
		Restart:        func() error { restarted.Store(true); return nil },
		AcquireHandoff: func() (func(), error) { return nil, nil }})
	if _, err := staged.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st); err == nil || !strings.Contains(err.Error(), "handoff reservation") {
		t.Fatalf("staged nil release: %v", err)
	}
	time.Sleep(10 * time.Millisecond)
	if restarted.Load() {
		t.Fatal("restart scheduled despite nil handoff release")
	}
}

func TestUpgradeAgentStagedRestartAndNoOpSelfChecks(t *testing.T) {
	newBin := []byte("#!new-binary")
	srv, sum := upgradeServer(t, newBin)
	dir := t.TempDir()
	bin := filepath.Join(dir, "forest-agent")
	os.WriteFile(bin, newBin, 0o755)
	restarted := make(chan struct{}, 2)
	var acquired, released atomic.Int32
	running := "old-running-sum"
	s := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", RunningSHA256: func() string { return running },
		RestartDelay: time.Millisecond, Restart: func() error { restarted <- struct{}{}; return nil },
		AcquireHandoff: func() (func(), error) { acquired.Add(1); return func() { released.Add(1) }, nil }})
	st := commands.NewTestStream("c", &commands.Collector{})
	// The staged binary matches, the running process is older: reserve before scheduling its restart.
	r, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st)
	if err != nil || !r.(UpgradeResult).Changed || acquired.Load() != 1 || released.Load() != 0 {
		t.Fatalf("%v %v acquired=%d released=%d", r, err, acquired.Load(), released.Load())
	}
	select {
	case <-restarted:
	case <-time.After(2 * time.Second):
		t.Fatal("no restart for the staged binary")
	}
	// Already installed and running is a true no-op: no reservation, no restart, and no callback is needed.
	running = sum
	noop := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", RunningSHA256: func() string { return running }})
	r, err = noop.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st)
	if err != nil || r.(UpgradeResult).Changed || r.(UpgradeResult).Version != "v1.0.0" {
		t.Fatalf("no-op: %v %v", r, err)
	}
	// A staged restart without a handoff callback is refused and never schedules a restart.
	running = "old-running-sum"
	var restartedBad atomic.Bool
	noCallback := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", RunningSHA256: func() string { return running },
		RestartDelay: time.Millisecond, Restart: func() error { restartedBad.Store(true); return nil }})
	if _, err := noCallback.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st); err == nil || !strings.Contains(err.Error(), "handoff") {
		t.Fatalf("staged restart without AcquireHandoff: %v", err)
	}
	time.Sleep(10 * time.Millisecond)
	if restartedBad.Load() {
		t.Fatal("restart scheduled without a handoff callback")
	}
	// Stage-only on the staged binary does not consume the callback either.
	var stagedAcquired atomic.Int32
	stageOnly := New(Deps{Runner: &runnertest.Fake{}, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", RunningSHA256: func() string { return running },
		AcquireHandoff: func() (func(), error) { stagedAcquired.Add(1); return func() {}, nil },
		Restart:        func() error { t.Error("restart after a stage-only staged upgrade"); return nil }})
	r, err = stageOnly.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum, Restart: new(bool)}, st)
	if err != nil || !r.(UpgradeResult).Changed || stagedAcquired.Load() != 0 {
		t.Fatalf("stage-only staged: %v %v acquired=%d", r, err, stagedAcquired.Load())
	}
}

func TestUpgradeAgentHandoffErrorReleaseAndRetry(t *testing.T) {
	newBin := []byte("#!new-binary")
	srv, sum := upgradeServer(t, newBin)
	dir := t.TempDir()
	bin := filepath.Join(dir, "forest-agent")
	os.WriteFile(bin, []byte("old"), 0o755)
	var failPreflight atomic.Bool
	failPreflight.Store(true)
	run := (&runnertest.Fake{}).OnFunc(bin+".new version", func(runnertest.Call) (runner.Result, error) {
		if failPreflight.Load() {
			return runner.Result{ExitCode: 126, Stderr: []byte("exec format error")}, nil
		}
		return runner.Result{Stdout: []byte("v1.1.0\n")}, nil
	})
	restarted := make(chan struct{}, 1)
	var acquired, released atomic.Int32
	s := New(Deps{Runner: run, HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0", RestartDelay: time.Millisecond,
		Restart:        func() error { restarted <- struct{}{}; return nil },
		AcquireHandoff: func() (func(), error) { acquired.Add(1); return func() { released.Add(1) }, nil }})
	st := commands.NewTestStream("c", &commands.Collector{})
	if _, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st); err == nil || !strings.Contains(err.Error(), "does not run") {
		t.Fatalf("failed preflight: %v", err)
	}
	if acquired.Load() != 1 || released.Load() != 1 {
		t.Fatalf("failed upgrade: acquired=%d released=%d", acquired.Load(), released.Load())
	}
	failPreflight.Store(false)
	r, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st)
	if err != nil || !r.(UpgradeResult).Changed || acquired.Load() != 2 || released.Load() != 1 {
		t.Fatalf("retry: %v %v acquired=%d released=%d", r, err, acquired.Load(), released.Load())
	}
	select {
	case <-restarted:
	case <-time.After(2 * time.Second):
		t.Fatal("no restart after the retried upgrade")
	}
}

func TestUpgradeAgentScheduleFailureReleasesHandoff(t *testing.T) {
	newBin := []byte("#!new-binary")
	srv, sum := upgradeServer(t, newBin)
	dir := t.TempDir()
	bin := filepath.Join(dir, "forest-agent")
	os.WriteFile(bin, []byte("old"), 0o755)
	var acquired, released atomic.Int32
	running := "old-running-sum"
	s := New(Deps{Runner: (&runnertest.Fake{}).On(bin+".new version", runner.Result{Stdout: []byte("v1.1.0\n")}), HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0",
		RunningSHA256:  func() string { return running },
		AcquireHandoff: func() (func(), error) { acquired.Add(1); return func() { released.Add(1) }, nil }})
	st := commands.NewTestStream("c", &commands.Collector{})
	// No restart callback: the swap succeeded but the restart cannot be scheduled, so the reservation is released.
	if _, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st); err == nil || !strings.Contains(err.Error(), "restart is not configured") {
		t.Fatalf("missing restart callback: %v", err)
	}
	if acquired.Load() != 1 || released.Load() != 1 {
		t.Fatalf("schedule failure: acquired=%d released=%d", acquired.Load(), released.Load())
	}
	// The staged binary is picked up by the next retry once a restart callback exists.
	restarted := make(chan struct{}, 1)
	s.d.Restart = func() error { restarted <- struct{}{}; return nil }
	s.d.RestartDelay = time.Millisecond
	r, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, st)
	if err != nil || !r.(UpgradeResult).Changed || acquired.Load() != 2 || released.Load() != 1 {
		t.Fatalf("staged retry: %v %v acquired=%d released=%d", r, err, acquired.Load(), released.Load())
	}
	select {
	case <-restarted:
	case <-time.After(2 * time.Second):
		t.Fatal("no restart on the staged retry")
	}
}

func TestUpgradeAgentAsyncRestartFailureReleasesHandoff(t *testing.T) {
	newBin := []byte("#!new-binary")
	srv, sum := upgradeServer(t, newBin)
	dir := t.TempDir()
	bin := filepath.Join(dir, "forest-agent")
	os.WriteFile(bin, []byte("old"), 0o755)
	released := make(chan struct{}, 1)
	var count atomic.Int32
	s := New(Deps{Runner: (&runnertest.Fake{}).On(bin+".new version", runner.Result{Stdout: []byte("v1.1.0\n")}), HTTP: srv.Client(), BinaryPath: bin, AgentVersion: "v1.0.0",
		RestartDelay:   time.Millisecond,
		Restart:        func() error { return errors.New("systemd restart failed") },
		AcquireHandoff: func() (func(), error) { return func() { count.Add(1); released <- struct{}{} }, nil }})
	if _, err := s.UpgradeAgent(context.Background(), UpgradePayload{Version: "v1.1.0", URL: srv.URL, SHA256: sum}, commands.NewTestStream("c", &commands.Collector{})); err != nil {
		t.Fatal(err)
	}
	select {
	case <-released:
	case <-time.After(2 * time.Second):
		t.Fatal("handoff not released after the asynchronous restart failed")
	}
	if count.Load() != 1 {
		t.Fatalf("released %d times, want 1", count.Load())
	}
}

func TestFactsRegistered(t *testing.T) {
	reg := commands.NewRegistry()
	s, _, st, _ := newSys(t, (&runnertest.Fake{}).On("docker", runner.Result{ExitCode: 1}))
	s.Register(reg)
	ex, _ := reg.Get("system.facts")
	r, err := ex.Execute(context.Background(), commands.Envelope{Payload: []byte(`{}`)}, st)
	if err != nil || r == nil {
		t.Fatal(err)
	}
	if len(reg.Types()) != 7 {
		t.Fatal(reg.Types())
	}
}
