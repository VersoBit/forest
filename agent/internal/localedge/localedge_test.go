package localedge

import (
	"os"
	"path/filepath"
	"reflect"
	"testing"

	"github.com/VersoBit/forest/agent/internal/hostfs"
)

func TestLoad(t *testing.T) {
	root := t.TempDir()
	f := hostfs.FS{Root: root}
	if c, err := Load(f, Path); err != nil || c.Enabled {
		t.Fatalf("absent file: %+v %v", c, err)
	}
	os.MkdirAll(filepath.Join(root, "etc/forest"), 0o755)
	os.WriteFile(f.P(Path), []byte("# forest-ctl\nFOREST_LOCAL_EDGE=1\nFOREST_LOCAL_EDGE_ADDR=172.17.0.1\nFOREST_LOCAL_EDGE_HTTP_PORT=8080\n"+
		"FOREST_LOCAL_EDGE_HTTPS_PORT=8443\nFOREST_LOCAL_EDGE_TRUST=172.30.0.2/32\nFOREST_WORKLOAD_SLICE=forest.slice\n"+
		"FOREST_LOCAL_EDGE_PANEL=172.30.0.2\nFOREST_LOCAL_EDGE_PROTECT=172.30.0.0/16, 172.31.0.0/24\nFOREST_PROJECT_NAME=forest\n"), 0o644)
	c, err := Load(f, Path)
	want := Config{Enabled: true, Addr: "172.17.0.1", HTTPPort: 8080, HTTPSPort: 8443, Trust: "172.30.0.2/32", WorkloadSlice: "forest.slice",
		Panel: "172.30.0.2", PanelPorts: []int{80, 443}, Protect: []string{"172.30.0.0/16", "172.31.0.0/24"}, ProjectName: "forest"}
	if err != nil || !reflect.DeepEqual(c, want) {
		t.Fatalf("got %+v %v", c, err)
	}
	if c.HTTPListen() != "172.17.0.1:8080" || c.HTTPSListen() != "172.17.0.1:8443" {
		t.Fatal(c.HTTPListen(), c.HTTPSListen())
	}
}

func TestParse(t *testing.T) {
	if c, err := Parse([]byte("FOREST_LOCAL_EDGE=0\nFOREST_LOCAL_EDGE_ADDR=nope\n")); err != nil || c.Enabled {
		t.Fatalf("disabled: %+v %v", c, err)
	}
	// Ports default to the contract's; the optional keys stay empty.
	c, err := Parse([]byte("FOREST_LOCAL_EDGE=1\nFOREST_LOCAL_EDGE_ADDR=10.0.0.1\nFOREST_LOCAL_EDGE_TRUST=10.1.0.0/24\n"))
	if err != nil || c.HTTPPort != 8080 || c.HTTPSPort != 8443 || c.WorkloadSlice != "" || c.Panel != "" || c.Protect != nil || c.ProjectName != "" {
		t.Fatalf("defaults: %+v %v", c, err)
	}
	base := "FOREST_LOCAL_EDGE=1\nFOREST_LOCAL_EDGE_ADDR=10.0.0.1\nFOREST_LOCAL_EDGE_TRUST=10.1.0.0/24\n"
	for _, bad := range []string{
		"FOREST_LOCAL_EDGE=1\nFOREST_LOCAL_EDGE_TRUST=10.1.0.0/24\n",
		"FOREST_LOCAL_EDGE=1\nFOREST_LOCAL_EDGE_ADDR=10.0.0.1\nFOREST_LOCAL_EDGE_TRUST=10.1.0.1\n",
		base + "FOREST_LOCAL_EDGE_HTTPS_PORT=443\n",
		base + "FOREST_LOCAL_EDGE_HTTP_PORT=8443\n",
		base + "FOREST_LOCAL_EDGE_HTTP_PORT=x\n",
		base + "FOREST_WORKLOAD_SLICE=../etc\n",
		base + "garbage\n",
		base + "FOREST_LOCAL_EDGE_PANEL=x\n",
		base + "FOREST_LOCAL_EDGE_PANEL=10.0.0.2\nFOREST_LOCAL_EDGE_PANEL_PORTS=80,0\n",
		base + "FOREST_LOCAL_EDGE_PANEL=10.0.0.2\nFOREST_LOCAL_EDGE_PANEL_PORTS=1,2,3,4,5\n",
		base + "FOREST_LOCAL_EDGE_PANEL=10.0.0.2\nFOREST_LOCAL_EDGE_PANEL_PORTS=http\n",
		base + "FOREST_LOCAL_EDGE_PROTECT=10.0.0.0/8,nope\n",
		base + "FOREST_LOCAL_EDGE_PROTECT=fd00::/8\n",
		base + "FOREST_PROJECT_NAME=Forest CP\n",
	} {
		if _, err := Parse([]byte(bad)); err == nil {
			t.Errorf("accepted %q", bad)
		}
	}
	c, err = Parse([]byte(base + "FOREST_LOCAL_EDGE_PANEL=10.0.0.2\nFOREST_LOCAL_EDGE_PANEL_PORTS=443, 8443\n"))
	if err != nil || !reflect.DeepEqual(c.PanelPorts, []int{443, 8443}) {
		t.Fatalf("panel ports: %v %v", c.PanelPorts, err)
	}
	// The workloads' slice: forest.slice unless set, none on other servers.
	if c.Slice() != "forest.slice" || (Config{}).Slice() != "" || (Config{Enabled: true, WorkloadSlice: "x.slice"}).Slice() != "x.slice" {
		t.Fatal("Slice()")
	}
}
