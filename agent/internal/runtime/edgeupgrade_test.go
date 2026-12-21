package runtime

import (
	"context"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

// A unit from before v0.10: no RuntimeDirectory, so /run/forest-edge (the admin socket's directory) never exists.
const preV010Unit = `# Managed by Forest
[Unit]
Description=Forest edge (Caddy/FrankenPHP)

[Service]
Type=notify
User=caddy
Group=caddy
SupplementaryGroups=forest shop
ExecStart=/usr/bin/caddy run --environ --config /etc/forest/caddy/config.json
`

func TestRefreshEdgeUnitUpgradesAnOldUnitOnce(t *testing.T) {
	fs := hostfs.FS{Root: t.TempDir()}
	if _, err := fs.WriteFile(EdgeUnitPath, []byte(preV010Unit), 0o644); err != nil {
		t.Fatal(err)
	}
	f := (&runnertest.Fake{}).On("getent passwd caddy", runner.Result{Stdout: []byte("caddy:x:998:998::/var/lib/caddy:/usr/sbin/nologin\n")})

	changed, err := RefreshEdgeUnit(context.Background(), f, fs)
	if err != nil || !changed {
		t.Fatalf("changed=%v err=%v", changed, err)
	}
	b, _ := fs.ReadFile(EdgeUnitPath)
	unit := string(b)
	for _, want := range []string{"RuntimeDirectory=forest-edge\n", "User=caddy\n", "SupplementaryGroups=forest shop\n", "ExecStart=/usr/bin/caddy run"} {
		if !strings.Contains(unit, want) {
			t.Fatalf("missing %q in:\n%s", want, unit)
		}
	}
	if strings.Contains(unit, "PHPRC") {
		t.Fatal("a Caddy unit became a FrankenPHP unit")
	}
	var restarted bool
	for _, c := range f.Calls() {
		restarted = restarted || c.Line == "systemctl restart forest-edge.service"
	}
	if !restarted {
		t.Fatalf("edge not restarted: %v", f.Calls())
	}

	// Current unit: nothing to do, nothing restarted.
	f2 := &runnertest.Fake{}
	if changed, err := RefreshEdgeUnit(context.Background(), f2, fs); err != nil || changed || len(f2.Calls()) != 0 {
		t.Fatalf("second refresh: changed=%v err=%v calls=%v", changed, err, f2.Calls())
	}
}

func TestRefreshEdgeUnitKeepsAFrankenPHPUnitFrankenPHP(t *testing.T) {
	fs := hostfs.FS{Root: t.TempDir()}
	old := "# Managed by Forest\n[Service]\nUser=caddy\nEnvironment=PHPRC=/etc/frankenphp\nExecStart=" + FrankenPHPBinary + " run --environ --config /etc/forest/caddy/config.json\n"
	if _, err := fs.WriteFile(EdgeUnitPath, []byte(old), 0o644); err != nil {
		t.Fatal(err)
	}
	f := (&runnertest.Fake{}).On("getent passwd caddy", runner.Result{Stdout: []byte("caddy:x:998:998::/var/lib/caddy:/usr/sbin/nologin\n")})
	if changed, err := RefreshEdgeUnit(context.Background(), f, fs); err != nil || !changed {
		t.Fatalf("changed=%v err=%v", changed, err)
	}
	b, _ := fs.ReadFile(EdgeUnitPath)
	for _, want := range []string{"Environment=PHPRC=/etc/frankenphp\n", "ExecStart=" + FrankenPHPBinary + " run", "RuntimeDirectory=forest-edge\n"} {
		if !strings.Contains(string(b), want) {
			t.Fatalf("missing %q in:\n%s", want, b)
		}
	}
}

// A versioned FrankenPHP executable for opt-in PHP 8.6 never becomes the edge binary or replaces the rollback unit.
func TestRefreshEdgeUnitKeepsSharedFrankenPhpEdgeWhenVersionedExists(t *testing.T) {
	fs := hostfs.FS{Root: t.TempDir()}
	if _, err := fs.WriteFile(EdgeUnitPath, []byte("# Managed by Forest\n[Service]\nUser=caddy\nEnvironment=PHPRC=/etc/frankenphp\nExecStart="+FrankenPHPBinary+" run --environ --config /etc/forest/caddy/config.json\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	mk(t, fs.Root, "/opt/forest/frankenphp/1.14.2")
	if _, err := fs.WriteFile(FrankenPHPVersionedBinary("1.14.2"), []byte("versioned"), 0o755); err != nil {
		t.Fatal(err)
	}
	f := (&runnertest.Fake{}).On("getent passwd caddy", runner.Result{Stdout: []byte("caddy:x:998:998::/var/lib/caddy:/usr/sbin/nologin\n")})
	if changed, err := RefreshEdgeUnit(context.Background(), f, fs); err != nil || !changed {
		t.Fatalf("changed=%v err=%v", changed, err)
	}
	b, _ := fs.ReadFile(EdgeUnitPath)
	unit := string(b)
	if !strings.Contains(unit, "ExecStart="+FrankenPHPBinary+" run") || strings.Contains(unit, FrankenPHPRoot) {
		t.Fatalf("versioned binary replaced the shared edge:\n%s", unit)
	}
}

func TestRefreshEdgeUnitLeavesOtherUnitsAlone(t *testing.T) {
	f := &runnertest.Fake{}
	// No unit (not an edge server).
	if changed, err := RefreshEdgeUnit(context.Background(), f, hostfs.FS{Root: t.TempDir()}); err != nil || changed {
		t.Fatalf("no unit: %v %v", changed, err)
	}
	// A unit Forest doesn't manage.
	fs := hostfs.FS{Root: t.TempDir()}
	_, _ = fs.WriteFile(EdgeUnitPath, []byte("[Service]\nExecStart=/usr/bin/caddy run\n"), 0o644)
	if changed, err := RefreshEdgeUnit(context.Background(), f, fs); err != nil || changed || len(f.Calls()) != 0 {
		t.Fatalf("foreign unit: %v %v %v", changed, err, f.Calls())
	}
}
