//go:build linux

package deploy

import (
	"bytes"
	"encoding/binary"
	"errors"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"syscall"
	"testing"

	"github.com/VersoBit/forest/agent/internal/hostfs"
)

func useEdgeUser(t *testing.T, name string) uint32 {
	t.Helper()
	u, err := user.Lookup(name)
	if err != nil {
		t.Fatal(err)
	}
	uid, err := strconv.ParseUint(u.Uid, 10, 32)
	if err != nil {
		t.Fatal(err)
	}
	old := EdgeUser
	EdgeUser = name
	t.Cleanup(func() { EdgeUser = old })
	return uint32(uid)
}

func TestEdgeReadACLEncoding(t *testing.T) {
	b := edgeReadACL(0o440, 4242)
	wantEntries := []aclEntry{
		{aclUserObj, 4, aclUndefinedID},
		{aclUser, 4, 4242},
		{aclGroupObj, 4, aclUndefinedID},
		{aclMask, 4, aclUndefinedID},
		{aclOther, 0, aclUndefinedID},
	}
	if len(b) != 4+8*len(wantEntries) {
		t.Fatalf("encoded length %d", len(b))
	}
	if got := binary.LittleEndian.Uint32(b[:4]); got != aclXattrVersion {
		t.Fatalf("version %d, want %d", got, aclXattrVersion)
	}
	for i, w := range wantEntries {
		off := 4 + i*8
		tag := binary.LittleEndian.Uint16(b[off:])
		perm := binary.LittleEndian.Uint16(b[off+2:])
		id := binary.LittleEndian.Uint32(b[off+4:])
		if tag != w.tag || perm != w.perm || id != w.id {
			t.Fatalf("entry %d = {%#x %d %#x}, want {%#x %d %#x}", i, tag, perm, id, w.tag, w.perm, w.id)
		}
		if i > 0 && w.tag <= wantEntries[i-1].tag {
			t.Fatalf("tags not sorted: %#x after %#x", w.tag, wantEntries[i-1].tag)
		}
	}
	if perm := binary.LittleEndian.Uint16(b[4+4*8+2:]); perm != 0 {
		t.Fatalf("other permission %d, want 0 (no world access)", perm)
	}
}

func TestGrantEdgeReadFileSetsAccessACL(t *testing.T) {
	cur, err := user.Current()
	if err != nil {
		t.Fatal(err)
	}
	uid := useEdgeUser(t, cur.Username)
	path := filepath.Join(t.TempDir(), "shop.env")
	if err := os.WriteFile(path, []byte("APP_KEY=secret\n"), 0o440); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(path, 0o440); err != nil {
		t.Fatal(err)
	}
	if err := grantEdgeReadFile(path); err != nil {
		if aclUnsupported(err) {
			t.Skipf("filesystem without POSIX ACLs: %v", err)
		}
		t.Fatal(err)
	}
	buf := make([]byte, 256)
	n, err := syscall.Getxattr(path, aclAccessXattr, buf)
	if err != nil {
		t.Fatal(err)
	}
	if want := edgeReadACL(0o440, uid); !bytes.Equal(buf[:n], want) {
		t.Fatalf("access ACL %x, want %x", buf[:n], want)
	}
	if fi, _ := os.Stat(path); fi.Mode().Perm() != 0o440 {
		t.Fatalf("mode %v, want 0440", fi.Mode().Perm())
	}

	// A missing edge user is not an error (nothing to grant).
	old := EdgeUser
	EdgeUser = "forest-no-edge-user"
	other := filepath.Join(t.TempDir(), "other.env")
	if err := os.WriteFile(other, []byte("X=1\n"), 0o400); err != nil {
		t.Fatal(err)
	}
	if err := grantEdgeReadFile(other); err != nil {
		t.Fatalf("missing edge user: %v", err)
	}
	EdgeUser = old

	// A real Setxattr failure is reported.
	if err := grantEdgeReadFile(filepath.Join(t.TempDir(), "missing.env")); err == nil {
		t.Fatal("missing file accepted")
	} else if !errors.Is(err, syscall.ENOENT) {
		t.Fatalf("unexpected error: %v", err)
	}
}

func TestWriteEnvFileGrantsEdgeReadOnEveryRewrite(t *testing.T) {
	cur, err := user.Current()
	if err != nil {
		t.Fatal(err)
	}
	uid := useEdgeUser(t, cur.Username)
	d := New(Options{FS: hostfs.FS{}, EnvDir: filepath.Join(t.TempDir(), "env")})
	path := d.o.FS.P(d.envFile("shop"))
	check := func(wantContent string) {
		t.Helper()
		b, err := os.ReadFile(path)
		if err != nil {
			t.Fatal(err)
		}
		if string(b) != wantContent {
			t.Fatalf("content %q, want %q", b, wantContent)
		}
		fi, err := os.Stat(path)
		if err != nil {
			t.Fatal(err)
		}
		if fi.Mode().Perm() != 0o440 {
			t.Fatalf("mode %v, want 0440", fi.Mode().Perm())
		}
		buf := make([]byte, 256)
		n, err := syscall.Getxattr(path, aclAccessXattr, buf)
		if err != nil {
			t.Fatal(err)
		}
		if want := edgeReadACL(0o440, uid); !bytes.Equal(buf[:n], want) {
			t.Fatalf("access ACL %x, want %x", buf[:n], want)
		}
	}
	changed, err := d.writeEnvFile("shop", "APP_KEY=one\n", nil)
	if err != nil {
		if aclUnsupported(err) {
			t.Skipf("filesystem without POSIX ACLs: %v", err)
		}
		t.Fatal(err)
	}
	if !changed {
		t.Fatal("first write should change")
	}
	check("APP_KEY=one\n")

	// Atomic rewrite: the replacement inode must get the edge ACL again.
	changed, err = d.writeEnvFile("shop", "APP_KEY=two\n", nil)
	if err != nil || !changed {
		t.Fatalf("rewrite: changed=%v err=%v", changed, err)
	}
	check("APP_KEY=two\n")

	// Same content: WriteFile keeps the inode, but the write still repairs a lost ACL.
	if err := syscall.Removexattr(path, aclAccessXattr); err != nil {
		t.Fatalf("remove ACL for repair test: %v", err)
	}
	changed, err = d.writeEnvFile("shop", "APP_KEY=two\n", nil)
	if err != nil || changed {
		t.Fatalf("same content: changed=%v err=%v", changed, err)
	}
	check("APP_KEY=two\n")
}
