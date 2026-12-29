package archive

import (
	"archive/tar"
	"bytes"
	"errors"
	"os"
	"path/filepath"
	"testing"
)

type entry struct {
	name, link, body string
	typ              byte
	mode             int64
}

func mkTar(t *testing.T, entries []entry) *bytes.Reader {
	t.Helper()
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	for _, e := range entries {
		typ := e.typ
		if typ == 0 {
			typ = tar.TypeReg
		}
		mode := e.mode
		if mode == 0 {
			mode = 0o644
			if typ == tar.TypeDir {
				mode = 0o755
			}
		}
		h := &tar.Header{Name: e.name, Mode: mode, Typeflag: typ, Linkname: e.link}
		if typ == tar.TypeReg {
			h.Size = int64(len(e.body))
		}
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		if typ == tar.TypeReg {
			if _, err := tw.Write([]byte(e.body)); err != nil {
				t.Fatal(err)
			}
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	return bytes.NewReader(buf.Bytes())
}

func TestChainedRelativeSymlinkEscape(t *testing.T) {
	opts := []struct {
		name string
		opt  Options
	}{
		{"runtime", Options{Strip: 1}},
		{"deploy", Options{AllowExternalSymlinks: true}},
	}
	for _, tc := range opts {
		t.Run(tc.name, func(t *testing.T) {
			base := t.TempDir()
			dst := filepath.Join(base, "dst")
			prefix := ""
			if tc.opt.Strip == 1 {
				prefix = "pkg/"
			}
			entries := []entry{
				{name: prefix + "a/sub", typ: tar.TypeSymlink, link: ".."},
				{name: prefix + "a/sub/out", typ: tar.TypeSymlink, link: "../../outside"},
				{name: prefix + "a/sub/out/pwn", typ: tar.TypeReg, body: "owned"},
			}
			if err := Extract(mkTar(t, entries), dst, tc.opt); err == nil {
				t.Fatal("chained relative symlink escape was accepted")
			}
			ents, err := os.ReadDir(base)
			if err != nil {
				t.Fatal(err)
			}
			if len(ents) != 1 || ents[0].Name() != "dst" {
				t.Fatalf("extraction wrote outside dst: %v", ents)
			}
			if _, err := os.Stat(filepath.Join(base, "outside", "pwn")); !errors.Is(err, os.ErrNotExist) {
				t.Fatalf("outside file exists: %v", err)
			}
		})
	}
}

func TestTypeRegRejectsSymlinkOverwrite(t *testing.T) {
	for _, tc := range []struct {
		name string
		opt  Options
	}{
		{"runtime", Options{}},
		{"deploy", Options{AllowExternalSymlinks: true}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			base := t.TempDir()
			outside := filepath.Join(base, "outside")
			if err := os.MkdirAll(outside, 0o755); err != nil {
				t.Fatal(err)
			}
			victim := filepath.Join(outside, "victim")
			if err := os.WriteFile(victim, []byte("original"), 0o644); err != nil {
				t.Fatal(err)
			}
			dst := filepath.Join(base, "dst")
			if err := os.MkdirAll(dst, 0o755); err != nil {
				t.Fatal(err)
			}
			if err := os.Symlink(victim, filepath.Join(dst, "target")); err != nil {
				t.Fatal(err)
			}
			err := Extract(mkTar(t, []entry{{name: "target", body: "pwned"}}), dst, tc.opt)
			if err == nil {
				t.Fatal("TypeReg overwrote a symlink")
			}
			if b, _ := os.ReadFile(victim); string(b) != "original" {
				t.Fatalf("victim changed to %q", b)
			}
		})
	}

	t.Run("symlink placed by archive", func(t *testing.T) {
		base := t.TempDir()
		outside := filepath.Join(base, "outside")
		if err := os.MkdirAll(outside, 0o755); err != nil {
			t.Fatal(err)
		}
		victim := filepath.Join(outside, "victim")
		if err := os.WriteFile(victim, []byte("original"), 0o644); err != nil {
			t.Fatal(err)
		}
		dst := filepath.Join(base, "dst")
		entries := []entry{
			{name: "target", typ: tar.TypeSymlink, link: victim},
			{name: "target", body: "pwned"},
		}
		if err := Extract(mkTar(t, entries), dst, Options{AllowExternalSymlinks: true}); err == nil {
			t.Fatal("TypeReg overwrote a symlink placed earlier in the archive")
		}
		if b, _ := os.ReadFile(victim); string(b) != "original" {
			t.Fatalf("victim changed to %q", b)
		}
	})
}

func TestSymlinkHardlinkEscape(t *testing.T) {
	t.Run("parent symlink", func(t *testing.T) {
		base := t.TempDir()
		outside := filepath.Join(base, "outside")
		if err := os.MkdirAll(outside, 0o755); err != nil {
			t.Fatal(err)
		}
		victim := filepath.Join(outside, "victim")
		if err := os.WriteFile(victim, []byte("original"), 0o644); err != nil {
			t.Fatal(err)
		}
		dst := filepath.Join(base, "dst")
		if err := os.MkdirAll(dst, 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.Symlink(outside, filepath.Join(dst, "link")); err != nil {
			t.Fatal(err)
		}
		entries := []entry{{name: "h", typ: tar.TypeLink, link: "link/victim"}}
		if err := Extract(mkTar(t, entries), dst, Options{AllowExternalSymlinks: true}); err == nil {
			t.Fatal("hardlink escaped through a symlink parent")
		}
		if _, err := os.Stat(filepath.Join(dst, "h")); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("hardlink target created: %v", err)
		}
	})

	t.Run("symlink source", func(t *testing.T) {
		base := t.TempDir()
		outside := filepath.Join(base, "outside")
		if err := os.MkdirAll(outside, 0o755); err != nil {
			t.Fatal(err)
		}
		victim := filepath.Join(outside, "victim")
		if err := os.WriteFile(victim, []byte("original"), 0o644); err != nil {
			t.Fatal(err)
		}
		dst := filepath.Join(base, "dst")
		entries := []entry{
			{name: "s", typ: tar.TypeSymlink, link: victim},
			{name: "h", typ: tar.TypeLink, link: "s"},
		}
		if err := Extract(mkTar(t, entries), dst, Options{AllowExternalSymlinks: true}); err == nil {
			t.Fatal("hardlink used a symlink as its source")
		}
		if _, err := os.Stat(filepath.Join(dst, "h")); !errors.Is(err, os.ErrNotExist) {
			t.Fatalf("hardlink target created: %v", err)
		}
	})

	t.Run("archive symlink parent", func(t *testing.T) {
		dst := t.TempDir()
		entries := []entry{
			{name: "file", body: "hello"},
			{name: "link", typ: tar.TypeSymlink, link: "."},
			{name: "h", typ: tar.TypeLink, link: "link/file"},
		}
		if err := Extract(mkTar(t, entries), dst, Options{}); err == nil {
			t.Fatal("hardlink used a symlink parent from the archive")
		}
	})
}

func TestValidHardlinkIntoUncreatedSubdir(t *testing.T) {
	for _, tc := range []struct {
		name   string
		opt    Options
		prefix string
	}{
		{"deploy", Options{AllowExternalSymlinks: true}, ""},
		{"runtime", Options{Strip: 1}, "pkg/"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			dst := t.TempDir()
			entries := []entry{
				{name: tc.prefix + "file", body: "hello"},
				{name: tc.prefix + "newdir/linked", typ: tar.TypeLink, link: tc.prefix + "file"},
			}
			if err := Extract(mkTar(t, entries), dst, tc.opt); err != nil {
				t.Fatal(err)
			}
			if b, _ := os.ReadFile(filepath.Join(dst, "newdir", "linked")); string(b) != "hello" {
				t.Fatalf("linked file = %q", b)
			}
			src, _ := os.Stat(filepath.Join(dst, "file"))
			link, _ := os.Stat(filepath.Join(dst, "newdir", "linked"))
			if !os.SameFile(src, link) {
				t.Fatal("hardlink is not the same file")
			}
		})
	}
}

func TestSymlinkPolicy(t *testing.T) {
	entries := func(link string) []entry {
		return []entry{{name: "public/storage", typ: tar.TypeSymlink, link: link}}
	}
	// Deploy allows links outside the release (e.g. shared/), including absolute ones.
	for _, link := range []string{"../storage/app/public", "/srv/forest/shared"} {
		dst := t.TempDir()
		if err := Extract(mkTar(t, entries(link)), dst, Options{AllowExternalSymlinks: true}); err != nil {
			t.Fatalf("deploy symlink %q: %v", link, err)
		}
		if got, _ := os.Readlink(filepath.Join(dst, "public", "storage")); got != link {
			t.Fatalf("link = %q, want %q", got, link)
		}
	}
	// Runtime accepts links inside dst and refuses absolute or escaping ones.
	if err := Extract(mkTar(t, entries("../storage")), t.TempDir(), Options{}); err != nil {
		t.Fatalf("inside symlink refused: %v", err)
	}
	for _, link := range []string{"../../../etc", "/etc/shadow"} {
		if err := Extract(mkTar(t, entries(link)), t.TempDir(), Options{}); err == nil {
			t.Fatalf("runtime accepted symlink %q", link)
		}
	}
}
