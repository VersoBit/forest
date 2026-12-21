package facts

import (
	"context"
	"encoding/json"
	"net"
	"os"
	"path/filepath"
	"strconv"
	"testing"

	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func write(t *testing.T, root, p, s string) {
	t.Helper()
	full := filepath.Join(root, p)
	os.MkdirAll(filepath.Dir(full), 0o755)
	if err := os.WriteFile(full, []byte(s), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestCollect(t *testing.T) {
	root := t.TempDir()
	write(t, root, "/etc/hostname", "web-1\n")
	write(t, root, "/etc/os-release", "NAME=\"Ubuntu\"\nID=ubuntu\nVERSION_ID=\"24.04\"\n")
	write(t, root, "/proc/sys/kernel/osrelease", "6.8.0-45-generic\n")
	write(t, root, "/proc/meminfo", "MemTotal:        4028440 kB\nMemFree: 1 kB\n")
	os.MkdirAll(filepath.Join(root, "/etc/php/8.4"), 0o755)
	os.MkdirAll(filepath.Join(root, "/etc/php/8.3"), 0o755)
	os.MkdirAll(filepath.Join(root, "/etc/php/mods-available"), 0o755)
	os.MkdirAll(filepath.Join(root, "/opt/forest/node/22.11.0"), 0o755)
	old := Interfaces
	Interfaces = func() ([]Interface, error) {
		return []Interface{
			{Name: "lo", Addrs: []net.IP{net.ParseIP("127.0.0.1")}},
			{Name: "docker0", Addrs: []net.IP{net.ParseIP("172.17.0.1")}},
			{Name: "eth1", Addrs: []net.IP{net.ParseIP("10.0.0.5")}},
			{Name: "eth0", Addrs: []net.IP{net.ParseIP("203.0.113.9"), net.ParseIP("2001:db8::1")}},
		}, nil
	}
	defer func() { Interfaces = old }()
	fr := (&runnertest.Fake{}).On("docker version", runner.Result{Stdout: []byte("27.3.1\n")})
	f, err := Collect(context.Background(), fr, hostfs.FS{Root: root}, "v1.0.0")
	if err != nil {
		t.Fatal(err)
	}
	if f.Hostname != "web-1" || f.OS.ID != "ubuntu" || f.OS.Version != "24.04" || f.Kernel != "6.8.0-45-generic" {
		t.Fatalf("%+v", f)
	}
	if f.MemoryBytes != 4028440*1024 || f.DiskBytes <= 0 || f.CPUs < 1 {
		t.Fatalf("%+v", f)
	}
	if *f.PublicIPv4 != "203.0.113.9" || *f.PrivateIPv4 != "10.0.0.5" || *f.Docker != "27.3.1" {
		t.Fatalf("%+v", f)
	}
	if len(f.Runtimes["php"]) != 2 || f.Runtimes["php"][1] != "8.4" || f.Runtimes["node"][0] != "22.11.0" {
		t.Fatalf("%+v", f.Runtimes)
	}
	b, _ := json.Marshal(f)
	var m map[string]any
	json.Unmarshal(b, &m)
	for _, k := range []string{"hostname", "os", "arch", "cpus", "memory_bytes", "disk_bytes", "agent_version"} {
		if _, ok := m[k]; !ok {
			t.Fatalf("missing %s", k)
		}
	}
	if _, ok := m["local_edge"]; ok || f.LocalEdge {
		t.Fatal("local_edge without local-edge.env")
	}
	write(t, root, "/etc/forest/local-edge.env", "FOREST_LOCAL_EDGE=1\nFOREST_LOCAL_EDGE_ADDR=172.17.0.1\nFOREST_LOCAL_EDGE_TRUST=172.30.0.0/16\n")
	if f, _ = Collect(context.Background(), fr, hostfs.FS{Root: root}, "v1.0.0"); !f.LocalEdge {
		t.Fatal("local_edge not reported")
	}
}

// routeTable renders /proc/net/route with default routes via the given interfaces (metric in order).
func routeTable(defaults ...string) string {
	s := "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
	s += "docker0\t000011AC\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n"
	for i, d := range defaults {
		s += d + "\t00000000\t0100000A\t0003\t0\t0\t" + strconv.Itoa(100*(i+1)) + "\t00000000\t0\t0\t0\n"
	}
	return s
}

func TestIPv4sIgnoreBridgesAndPreferTheDefaultRoute(t *testing.T) {
	ip := func(s ...string) []net.IP {
		var out []net.IP
		for _, a := range s {
			out = append(out, net.ParseIP(a))
		}
		return out
	}
	str := func(p *string) string {
		if p == nil {
			return "<nil>"
		}
		return *p
	}
	cases := []struct {
		name     string
		ifs      []Interface
		route    string
		pub, prv string
	}{
		{"docker host without a private network (the incident)", []Interface{
			{"lo", ip("127.0.0.1")}, {"eth0", ip("203.0.113.9")}, {"docker0", ip("172.17.0.1")}, {"br-1a2b3c", ip("172.18.0.1")}, {"veth12ab", ip("169.254.1.1")},
		}, routeTable("eth0"), "203.0.113.9", "<nil>"},
		{"overlays and VPNs are not the host's private address", []Interface{
			{"tailscale0", ip("100.101.102.103")}, {"wg-forest", ip("10.200.0.2")}, {"cni0", ip("10.42.0.1")}, {"flannel.1", ip("10.42.0.0")},
			{"cali1234", ip("10.1.1.1")}, {"vxlan.calico", ip("10.1.1.2")}, {"ens3", ip("203.0.113.9")},
		}, routeTable("ens3"), "203.0.113.9", "<nil>"},
		{"public default route, private network on a second NIC", []Interface{
			{"docker0", ip("172.17.0.1")}, {"ens10", ip("10.0.0.3")}, {"eth0", ip("203.0.113.9")},
		}, routeTable("eth0"), "203.0.113.9", "10.0.0.3"},
		{"the default route's private address wins over another NIC's", []Interface{
			{"ens4", ip("192.168.50.2")}, {"ens5", ip("172.31.5.10")},
		}, routeTable("ens5", "ens4"), "<nil>", "172.31.5.10"},
		{"no route table: real interfaces in order", []Interface{
			{"docker0", ip("172.17.0.1")}, {"enp1s0", ip("192.168.1.20")},
		}, "", "<nil>", "192.168.1.20"},
	}
	old := Interfaces
	defer func() { Interfaces = old }()
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			root := t.TempDir()
			if c.route != "" {
				write(t, root, "/proc/net/route", c.route)
			}
			Interfaces = func() ([]Interface, error) { return c.ifs, nil }
			pub, prv := ipv4s(DefaultRouteInterface(hostfs.FS{Root: root}))
			if str(pub) != c.pub || str(prv) != c.prv {
				t.Fatalf("public %s private %s, want %s %s", str(pub), str(prv), c.pub, c.prv)
			}
		})
	}
}

func TestDefaultRouteInterface(t *testing.T) {
	root := t.TempDir()
	if DefaultRouteInterface(hostfs.FS{Root: root}) != "" {
		t.Fatal("no table, no interface")
	}
	write(t, root, "/proc/net/route", routeTable("wlan0", "eth0"))
	if got := DefaultRouteInterface(hostfs.FS{Root: root}); got != "wlan0" {
		t.Fatal(got)
	}
}

func TestDockerAbsentIsNull(t *testing.T) {
	fr := (&runnertest.Fake{}).On("docker", runner.Result{ExitCode: 127})
	f, _ := Collect(context.Background(), fr, hostfs.FS{Root: t.TempDir()}, "dev")
	b, _ := json.Marshal(f)
	var m map[string]any
	json.Unmarshal(b, &m)
	if v, ok := m["docker"]; !ok || v != nil {
		t.Fatalf("docker should be null: %s", b)
	}
}

func TestCollectReportsEmbeddedAndVersionedFrankenPHPAndAvailablePHP(t *testing.T) {
	root := t.TempDir()
	write(t, root, "/etc/hostname", "web-1\n")
	write(t, root, "/etc/os-release", "ID=ubuntu\nVERSION_ID=\"26.04\"\nVERSION_CODENAME=resolute\n")
	os.MkdirAll(filepath.Join(root, "/etc/php/8.5"), 0o755)
	os.MkdirAll(filepath.Join(root, "/etc/php/8.6"), 0o755)
	for _, p := range []string{"/usr/local/bin/frankenphp", "/opt/forest/frankenphp/1.14.2/frankenphp"} {
		full := filepath.Join(root, p)
		os.MkdirAll(filepath.Dir(full), 0o755)
		if err := os.WriteFile(full, []byte("bin"), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	fr := &runnertest.Fake{}
	fr.On(root+"/usr/local/bin/frankenphp version", runner.Result{Stdout: []byte("FrankenPHP v1.13.6 PHP 8.5.13 Caddy v2.11.9 h1:x\n")})
	fr.On(root+"/opt/forest/frankenphp/1.14.2/frankenphp version", runner.Result{Stdout: []byte("FrankenPHP v1.14.2 PHP 8.6.1 Caddy v2.11.9 h1:y\n")})
	fr.On("apt-cache search", runner.Result{Stdout: []byte("php8.5-cli - command-line interpreter for the PHP scripting language\nphp8.6-cli - command-line interpreter for the PHP scripting language\n")})

	f, err := Collect(context.Background(), fr, hostfs.FS{Root: root}, "v1.2.3")
	if err != nil {
		t.Fatal(err)
	}
	if got := f.Runtimes["php"]; len(got) != 2 || got[0] != "8.5" || got[1] != "8.6" {
		t.Fatalf("host CLI php runtimes: %v", got)
	}
	if f.FrankenPHP == nil || f.FrankenPHP.Binary != "/usr/local/bin/frankenphp" || f.FrankenPHP.Version != "1.13.6" || f.FrankenPHP.PHPVersion != "8.5.13" {
		t.Fatalf("shared frankenphp facts: %+v", f.FrankenPHP)
	}
	if len(f.FrankenPHP.Versioned) != 1 {
		t.Fatalf("versioned frankenphp: %+v", f.FrankenPHP.Versioned)
	}
	v := f.FrankenPHP.Versioned[0]
	if v.Binary != "/opt/forest/frankenphp/1.14.2/frankenphp" || v.Version != "1.14.2" || v.PHPVersion != "8.6.1" {
		t.Fatalf("versioned frankenphp entry: %+v", v)
	}
	if len(f.PHPAvailable) != 2 || f.PHPAvailable[0] != "8.5" || f.PHPAvailable[1] != "8.6" {
		t.Fatalf("php_available: %v", f.PHPAvailable)
	}
	b, _ := json.Marshal(f)
	var m map[string]any
	json.Unmarshal(b, &m)
	frObj, ok := m["frankenphp"].(map[string]any)
	if !ok || frObj["php_version"] != "8.5.13" {
		t.Fatalf("facts.frankenphp: %s", b)
	}
	if _, ok := m["runtimes"].(map[string]any)["php"]; !ok {
		t.Fatalf("runtimes.php missing: %s", b)
	}
}
