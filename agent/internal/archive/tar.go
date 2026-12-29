package archive

import (
	"archive/tar"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"path/filepath"
	"strings"
)

// Options configures Extract.
type Options struct {
	// Strip removes this many leading path components from every member name.
	Strip int
	// AllowExternalSymlinks allows symlink entries to point outside the destination. Symlinks are never followed
	// during extraction either way.
	AllowExternalSymlinks bool
}

// Extract untars r into dst safely: member names must stay inside dst, and nothing is ever written through a
// symlink (a malicious archive cannot place `x -> /etc` and then `x/passwd`, nor chain relative links to escape).
func Extract(r io.Reader, dst string, opt Options) error {
	if err := os.MkdirAll(dst, 0o755); err != nil {
		return err
	}
	root, err := filepath.Abs(dst)
	if err != nil {
		return err
	}
	tr := tar.NewReader(r)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return nil
		}
		if err != nil {
			return fmt.Errorf("read tar: %w", err)
		}
		rel, ok, err := cleanRel(h.Name, opt.Strip)
		if err != nil {
			return err
		}
		if !ok {
			continue
		}
		target := filepath.Join(root, rel)
		if !inside(root, target) {
			return fmt.Errorf("tar member %q escapes the destination", h.Name)
		}
		if err := NoSymlinkParents(root, filepath.Dir(target)); err != nil {
			return fmt.Errorf("tar member %q: %w", h.Name, err)
		}
		mode := os.FileMode(h.Mode).Perm()
		switch h.Typeflag {
		case tar.TypeDir:
			if st, err := os.Lstat(target); err == nil && st.Mode()&os.ModeSymlink != 0 {
				return fmt.Errorf("tar member %q would overwrite a symlink", h.Name)
			}
			if err := os.MkdirAll(target, mode|0o700); err != nil {
				return err
			}
		case tar.TypeReg:
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			if st, err := os.Lstat(target); err == nil && st.Mode()&os.ModeSymlink != 0 {
				return fmt.Errorf("tar member %q would overwrite a symlink", h.Name)
			}
			f, err := os.OpenFile(target, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, mode)
			if err != nil {
				return err
			}
			if _, err := io.Copy(f, tr); err != nil {
				f.Close()
				return err
			}
			if err := f.Close(); err != nil {
				return err
			}
		case tar.TypeSymlink:
			if !opt.AllowExternalSymlinks {
				if filepath.IsAbs(h.Linkname) || strings.HasPrefix(h.Linkname, "/") {
					return fmt.Errorf("tar: absolute symlink %q -> %q", h.Name, h.Linkname)
				}
				if !inside(root, filepath.Join(filepath.Dir(target), h.Linkname)) {
					return fmt.Errorf("tar: symlink escapes destination: %q -> %q", h.Name, h.Linkname)
				}
			}
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			if err := os.Remove(target); err != nil && !errors.Is(err, os.ErrNotExist) {
				return err
			}
			if err := os.Symlink(h.Linkname, target); err != nil {
				return err
			}
		case tar.TypeLink:
			src, err := linkPath(root, h.Linkname, opt.Strip)
			if err != nil {
				return fmt.Errorf("hard link %q: %w", h.Name, err)
			}
			if err := NoSymlinkParents(root, filepath.Dir(src)); err != nil {
				return fmt.Errorf("hard link %q: %w", h.Name, err)
			}
			if st, err := os.Lstat(src); err != nil {
				return fmt.Errorf("hard link %q: %w", h.Name, err)
			} else if st.Mode()&os.ModeSymlink != 0 {
				return fmt.Errorf("hard link %q: %s is a symlink", h.Name, h.Linkname)
			}
			if st, err := os.Lstat(target); err == nil && st.Mode()&os.ModeSymlink != 0 {
				return fmt.Errorf("tar member %q would overwrite a symlink", h.Name)
			}
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			if err := os.Link(src, target); err != nil {
				return err
			}
		default:
			// Devices, fifos etc. are ignored.
		}
	}
}

// cleanRel validates a tar member name and returns its cleaned relative path below root after stripping. ok is false
// for entries that are empty or stripped away.
func cleanRel(raw string, strip int) (string, bool, error) {
	if strings.HasPrefix(raw, "/") || filepath.IsAbs(raw) {
		return "", false, fmt.Errorf("tar: absolute path %q", raw)
	}
	if strings.ContainsRune(raw, 0) {
		return "", false, fmt.Errorf("tar: invalid path %q", raw)
	}
	for _, part := range strings.Split(raw, "/") {
		if part == ".." {
			return "", false, fmt.Errorf("tar: path traversal in %q", raw)
		}
	}
	cleaned := path.Clean(strings.TrimPrefix(raw, "./"))
	if cleaned == "." {
		return "", false, nil
	}
	parts := strings.Split(strings.Trim(cleaned, "/"), "/")
	if len(parts) <= strip {
		return "", false, nil
	}
	rel := filepath.Join(parts[strip:]...)
	if rel == "" || rel == "." {
		return "", false, nil
	}
	return rel, true, nil
}

func linkPath(root, raw string, strip int) (string, error) {
	if strings.HasPrefix(raw, "/") || filepath.IsAbs(raw) {
		return "", fmt.Errorf("absolute path %q", raw)
	}
	if strings.ContainsRune(raw, 0) {
		return "", fmt.Errorf("invalid path %q", raw)
	}
	for _, part := range strings.Split(raw, "/") {
		if part == ".." {
			return "", fmt.Errorf("path traversal in %q", raw)
		}
	}
	cleaned := path.Clean(strings.TrimPrefix(raw, "./"))
	parts := strings.Split(strings.Trim(cleaned, "/"), "/")
	if cleaned == "." || len(parts) <= strip {
		return "", fmt.Errorf("bad hard link %q", raw)
	}
	src := filepath.Join(root, filepath.Join(parts[strip:]...))
	if src == root || !inside(root, src) {
		return "", fmt.Errorf("hard link %q escapes the destination", raw)
	}
	return src, nil
}

func inside(root, p string) bool {
	return p == root || strings.HasPrefix(p, root+string(filepath.Separator))
}

// NoSymlinkParents checks that no parent of dir below root is a symbolic link.
func NoSymlinkParents(root, dir string) error {
	rel, err := filepath.Rel(root, dir)
	if err != nil || strings.HasPrefix(rel, "..") {
		return errors.New("path escapes root")
	}
	if rel == "." {
		return nil
	}
	cur := root
	for _, part := range strings.Split(rel, string(filepath.Separator)) {
		cur = filepath.Join(cur, part)
		st, err := os.Lstat(cur)
		if errors.Is(err, os.ErrNotExist) {
			return nil
		}
		if err != nil {
			return err
		}
		if st.Mode()&os.ModeSymlink != 0 {
			return fmt.Errorf("parent %s is a symlink", cur)
		}
	}
	return nil
}
