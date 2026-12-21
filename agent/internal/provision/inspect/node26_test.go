package inspect

import (
	"context"
	"os"
	"testing"

	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func TestNode26ToolchainSymlinkIsForest(t *testing.T) {
	fs := writeFiles(t, map[string]string{
		"/opt/forest/node/26.15.1/bin/node":            "",
		"/opt/forest/toolchains/node/26.15.1/bin/node": "",
		"/opt/forest/toolchains/node/26.15.1/bin/npm":  "",
	})
	if err := os.MkdirAll(fs.P("/usr/local/bin"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink("/opt/forest/toolchains/node/26.15.1/bin/node", fs.P("/usr/local/bin/node")); err != nil {
		t.Fatal(err)
	}
	in := New(Deps{Runner: &runnertest.Fake{}, FS: fs, OwnerUID: os.Getuid()})
	r := &Report{}
	nodes := in.nodes(context.Background(), r)
	got := map[string]string{}
	for _, n := range nodes {
		got[n.Path] = n.Source + " " + n.Version
	}
	if got["/usr/local/bin/node"] != "forest 26.15.1" {
		t.Fatalf("/usr/local/bin/node = %q (%v)", got["/usr/local/bin/node"], got)
	}
	if got["/opt/forest/node/26.15.1/bin/node"] != "forest 26.15.1" {
		t.Fatalf("/opt/forest node = %q (%v)", got["/opt/forest/node/26.15.1/bin/node"], got)
	}
}
