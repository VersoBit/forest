package kopia

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/volumes"
)

const noFollow = syscall.O_NOFOLLOW

// snapshotJSON matches the real Kopia v0.23.1 `snapshot create --json` stdout output.
type snapshotJSON struct {
	ID     string `json:"id"`
	Source struct {
		Host     string `json:"host"`
		UserName string `json:"userName"`
		Path     string `json:"path"`
	} `json:"source"`
	RootEntry struct {
		Obj  string `json:"obj"`
		Summ struct {
			Size  int64 `json:"size"`
			Files int64 `json:"files"`
			Dirs  int64 `json:"dirs"`
		} `json:"summ"`
	} `json:"rootEntry"`
}

// VolumeBackupPayload is kopia.volume.backup.
type VolumeBackupPayload struct {
	Volume      volumes.Ref `json:"volume"`
	Kopia       RepoConfig  `json:"kopia"`
	SourcePath  string      `json:"source_path"`
	Consistency string      `json:"consistency,omitempty"`
	Compression string      `json:"compression,omitempty"`
}

// Secrets returns sensitive values for log masking.
func (p VolumeBackupPayload) Secrets() []string { return p.Kopia.Secrets() }

// VolumeBackupResult is kopia.volume.backup's result.
type VolumeBackupResult struct {
	SnapshotID    string   `json:"snapshot_id"`
	RootID        string   `json:"root_id"`
	SourceHost    string   `json:"source_host"`
	SourcePath    string   `json:"source_path"`
	SizeBytes     int64    `json:"size_bytes"`
	UploadedBytes int64    `json:"uploaded_bytes,omitempty"`
	Files         int64    `json:"files"`
	Dirs          int64    `json:"dirs,omitempty"`
	DurationMS    int64    `json:"duration_ms,omitempty"`
	Containers    []string `json:"containers,omitempty"`
	KopiaVersion  string   `json:"kopia_version,omitempty"`
}

// VolumeBackup snapshots a volume directly into the org's Kopia repository (no local archive staging file).
func (s *Service) VolumeBackup(ctx context.Context, p VolumeBackupPayload, st commands.Stream) (any, error) {
	start := time.Now()
	if !volSrcPathRe.MatchString(p.SourcePath) {
		return nil, payloadErr("invalid source_path %q", p.SourcePath)
	}
	if err := s.d.Volumes.Check(p.Volume); err != nil {
		return nil, err
	}
	sess, cleanup, err := s.openSession(ctx, p.Kopia, st)
	if err != nil {
		return nil, err
	}
	defer cleanup()

	root, realPath, resume, touched, err := s.d.Volumes.OpenForSnapshot(ctx, p.Volume, p.Consistency, st)
	if err != nil {
		return nil, err
	}
	defer root.Close()
	defer resume()

	override := p.Kopia.user() + "@" + p.Kopia.SourceHost + ":" + p.SourcePath
	out, _, err := sess.run(ctx, nil, nil, st.Stderr(),
		"snapshot", "create", realPath,
		"--override-source", override,
		"--parallel=2",
		"--json",
	)
	resume()
	if err != nil {
		return nil, fmt.Errorf("kopia volume backup %s: %w", p.Volume.ID, err)
	}
	snap, err := parseSnapshotJSON(out)
	if err != nil {
		return nil, err
	}
	fmt.Fprintf(st.Stdout(), "kopia snapshot %s of volume %s: %d files, %d bytes\n", snap.ID, p.Volume.ID, snap.RootEntry.Summ.Files, snap.RootEntry.Summ.Size)
	return VolumeBackupResult{
		SnapshotID:   snap.ID,
		RootID:       snap.RootEntry.Obj,
		SourceHost:   snap.Source.Host,
		SourcePath:   snap.Source.Path,
		SizeBytes:    snap.RootEntry.Summ.Size,
		Files:        snap.RootEntry.Summ.Files,
		Dirs:         snap.RootEntry.Summ.Dirs,
		DurationMS:   time.Since(start).Milliseconds(),
		Containers:   touched,
		KopiaVersion: p.Kopia.Binary.Version,
	}, nil
}

// VolumeRestorePayload is kopia.volume.restore.
type VolumeRestorePayload struct {
	Mode          string            `json:"mode"` // volume | paths
	Volume        volumes.Ref       `json:"volume"`
	Kopia         RepoConfig        `json:"kopia"`
	RootID        string            `json:"root_id"`
	SizeBytes     int64             `json:"size_bytes,omitempty"`
	Labels        map[string]string `json:"labels,omitempty"`
	Paths         []string          `json:"paths,omitempty"`
	TargetSubpath string            `json:"target_subpath,omitempty"`
	Overwrite     bool              `json:"overwrite,omitempty"`
}

// Secrets returns sensitive values for log masking.
func (p VolumeRestorePayload) Secrets() []string { return p.Kopia.Secrets() }

// VolumeRestoreResult is kopia.volume.restore's result.
type VolumeRestoreResult struct {
	Bytes         int64    `json:"bytes"`
	Files         int64    `json:"files"`
	DurationMS    int64    `json:"duration_ms,omitempty"`
	RestoredPaths []string `json:"restored_paths,omitempty"`
}

// VolumeRestore restores either a whole snapshot into a new/empty volume or selected relative paths into an existing
// volume through os.Root (never following symlinks in destination parent directories).
func (s *Service) VolumeRestore(ctx context.Context, p VolumeRestorePayload, st commands.Stream) (any, error) {
	start := time.Now()
	if !kopiaRootIDRe.MatchString(p.RootID) {
		return nil, payloadErr("invalid root_id %q", p.RootID)
	}
	if err := s.d.Volumes.Check(p.Volume); err != nil {
		return nil, err
	}
	switch p.Mode {
	case "volume":
		sess, cleanup, err := s.openSession(ctx, p.Kopia, st)
		if err != nil {
			return nil, err
		}
		defer cleanup()

		root, realPath, err := s.d.Volumes.PrepareEmptyForRestore(ctx, p.Volume, p.SizeBytes, p.Labels, 0, st)
		if err != nil {
			return nil, err
		}
		defer root.Close()

		if _, _, err := sess.run(ctx, nil, st.Stdout(), st.Stderr(),
			"snapshot", "restore", p.RootID, realPath,
			"--overwrite-directories",
			"--parallel=2",
		); err != nil {
			return nil, fmt.Errorf("kopia restore into volume %s: %w", p.Volume.ID, err)
		}
		files, bytes, err := countTree(realPath)
		if err != nil {
			return nil, err
		}
		fmt.Fprintf(st.Stdout(), "restored %d files (%d bytes) into volume %s\n", files, bytes, p.Volume.ID)
		return VolumeRestoreResult{Bytes: bytes, Files: files, DurationMS: time.Since(start).Milliseconds()}, nil

	case "paths":
		if len(p.Paths) == 0 || len(p.Paths) > 200 {
			return nil, payloadErr("paths must contain 1..200 relative entries")
		}
		cleanPaths := make([]string, 0, len(p.Paths))
		for _, raw := range p.Paths {
			rel, err := cleanRelPath(raw)
			if err != nil {
				return nil, payloadErr("invalid path %q: %v", raw, err)
			}
			cleanPaths = append(cleanPaths, rel)
		}
		targetSub := ""
		if strings.TrimSpace(p.TargetSubpath) != "" {
			var err error
			if targetSub, err = cleanRelPath(p.TargetSubpath); err != nil {
				return nil, payloadErr("invalid target_subpath %q: %v", p.TargetSubpath, err)
			}
		}

		sess, cleanup, err := s.openSession(ctx, p.Kopia, st)
		if err != nil {
			return nil, err
		}
		defer cleanup()

		dstRoot, _, err := s.d.Volumes.OpenForWrite(ctx, p.Volume)
		if err != nil {
			return nil, err
		}
		defer dstRoot.Close()

		stage, err := os.MkdirTemp(sess.dir, "restore-*")
		if err != nil {
			return nil, err
		}
		defer os.RemoveAll(stage)

		var totalFiles, totalBytes int64
		for i, rel := range cleanPaths {
			itemStage := filepath.Join(stage, fmt.Sprintf("item-%d", i), filepath.FromSlash(rel))
			if err := os.MkdirAll(filepath.Dir(itemStage), 0o700); err != nil {
				return nil, err
			}
			if _, _, err := sess.run(ctx, nil, st.Stdout(), st.Stderr(),
				"snapshot", "restore", p.RootID+"/"+rel, itemStage,
				"--parallel=2",
			); err != nil {
				return nil, fmt.Errorf("kopia restore path %s: %w", rel, err)
			}
			destRel := rel
			if targetSub != "" {
				destRel = path.Join(targetSub, rel)
			}
			f, b, err := copyIntoRoot(dstRoot, itemStage, destRel, p.Overwrite)
			if err != nil {
				return nil, fmt.Errorf("copy restored path %s: %w", rel, err)
			}
			totalFiles += f
			totalBytes += b
		}
		fmt.Fprintf(st.Stdout(), "restored %d selected path(s) (%d files, %d bytes) into volume %s\n", len(cleanPaths), totalFiles, totalBytes, p.Volume.ID)
		return VolumeRestoreResult{
			Bytes:         totalBytes,
			Files:         totalFiles,
			DurationMS:    time.Since(start).Milliseconds(),
			RestoredPaths: cleanPaths,
		}, nil

	default:
		return nil, payloadErr("mode must be volume or paths")
	}
}

// VolumeDrillPayload is kopia.volume.drill.
type VolumeDrillPayload struct {
	Drill             string              `json:"drill"`
	Kopia             RepoConfig          `json:"kopia"`
	RootID            string              `json:"root_id"`
	UncompressedBytes int64               `json:"uncompressed_bytes,omitempty"`
	Checks            volumes.DrillChecks `json:"checks"`
}

// Secrets returns sensitive values for log masking.
func (p VolumeDrillPayload) Secrets() []string { return p.Kopia.Secrets() }

// VolumeDrill restores a Kopia volume snapshot into a scratch directory, checks file count tolerance, and deletes it.
func (s *Service) VolumeDrill(ctx context.Context, p VolumeDrillPayload, st commands.Stream) (any, error) {
	start := time.Now()
	if !idRe.MatchString(p.Drill) {
		return nil, payloadErr("invalid drill id %q", p.Drill)
	}
	if !kopiaRootIDRe.MatchString(p.RootID) {
		return nil, payloadErr("invalid root_id %q", p.RootID)
	}
	if p.UncompressedBytes < 0 || p.Checks.TolerancePercent < 0 || p.Checks.TolerancePercent > 100 {
		return nil, payloadErr("sizes and the tolerance must be positive (tolerance at most 100)")
	}
	res := volumes.DrillResult{Status: "passed", Checks: []volumes.DrillCheck{}}
	done := func() (any, error) {
		res.DurationMS = time.Since(start).Milliseconds()
		for _, c := range res.Checks {
			mark := "ok"
			if !c.Passed {
				mark = "FAILED"
			}
			fmt.Fprintf(st.Stdout(), "%s %s: %s\n", mark, c.Name, c.Detail)
		}
		fmt.Fprintf(st.Stdout(), "drill %s in %s\n", res.Status, time.Duration(res.DurationMS)*time.Millisecond)
		return res, nil
	}
	add := func(name string, passed bool, format string, a ...any) {
		res.Checks = append(res.Checks, volumes.DrillCheck{Name: name, Passed: passed, Detail: fmt.Sprintf(format, a...)})
		if !passed {
			res.Status = "failed"
		}
	}

	scratch, err := s.d.Volumes.CheckDrillRoom(p.Drill, p.UncompressedBytes)
	if err != nil {
		res.Status, res.Reason = "skipped", err.Error()
		return done()
	}
	defer func() {
		if rmErr := os.RemoveAll(scratch); rmErr != nil {
			fmt.Fprintf(st.Stderr(), "removing %s: %v\n", scratch, rmErr)
		}
	}()
	_ = os.RemoveAll(scratch)
	if err := os.MkdirAll(scratch, 0o700); err != nil {
		return nil, err
	}

	sess, cleanup, err := s.openSession(ctx, p.Kopia, st)
	if err != nil {
		add("restore", false, "%v", err)
		return done()
	}
	defer cleanup()

	t := time.Now()
	if _, _, err := sess.run(ctx, nil, st.Stdout(), st.Stderr(),
		"snapshot", "restore", p.RootID, scratch,
		"--overwrite-directories",
		"--parallel=2",
	); err != nil {
		res.RestoreMS = time.Since(t).Milliseconds()
		add("restore", false, "%v", err)
		return done()
	}
	res.RestoreMS = time.Since(t).Milliseconds()
	files, bytes, err := countTree(scratch)
	if err != nil {
		add("restore", false, "%v", err)
		return done()
	}
	res.Files, res.Bytes = files, bytes
	add("restore", true, "%d files, %d bytes restored in %s", files, bytes, time.Duration(res.RestoreMS)*time.Millisecond)
	tol := p.Checks.TolerancePercent
	if tol == 0 {
		tol = 10
	}
	if p.Checks.Files > 0 {
		add("files", volumes.Within(files, p.Checks.Files, tol), "%d files, %d in the snapshot (±%g%%)", files, p.Checks.Files, tol)
	}
	return done()
}

func parseSnapshotJSON(raw string) (snapshotJSON, error) {
	var snap snapshotJSON
	trimmed := strings.TrimSpace(raw)
	if err := json.Unmarshal([]byte(trimmed), &snap); err != nil {
		return snap, fmt.Errorf("parse kopia snapshot JSON: %w", err)
	}
	if snap.ID == "" || snap.RootEntry.Obj == "" {
		return snap, errors.New("kopia snapshot JSON missing id or rootEntry.obj")
	}
	return snap, nil
}

func cleanRelPath(raw string) (string, error) {
	raw = strings.TrimSpace(raw)
	if raw == "" || strings.HasPrefix(raw, "/") || strings.ContainsRune(raw, 0) || strings.Contains(raw, `\`) {
		return "", errors.New("must be a relative posix path")
	}
	for _, seg := range strings.Split(strings.TrimSuffix(raw, "/"), "/") {
		if seg == "" || seg == "." || seg == ".." {
			return "", errors.New("must not contain empty, '.' or '..' segments")
		}
	}
	return strings.TrimSuffix(raw, "/"), nil
}

func countTree(root string) (files, bytes int64, err error) {
	err = filepath.WalkDir(root, func(_ string, d fs.DirEntry, werr error) error {
		if werr != nil {
			return werr
		}
		if d.Type().IsRegular() {
			info, ierr := d.Info()
			if ierr != nil {
				return ierr
			}
			files++
			bytes += info.Size()
		}
		return nil
	})
	return files, bytes, err
}

// copyIntoRoot copies a staged file, symlink, or directory tree at srcPath into dstRoot at destRel strictly through
// os.Root so symlinks inside the live volume can never redirect writes outside the volume.
func copyIntoRoot(dstRoot *os.Root, srcPath, destRel string, overwrite bool) (files, bytes int64, err error) {
	info, err := os.Lstat(srcPath)
	if err != nil {
		return 0, 0, err
	}
	if err := ensureSafeParents(dstRoot, destRel); err != nil {
		return 0, 0, err
	}
	asRoot := os.Geteuid() == 0
	switch {
	case info.IsDir():
		if err := ensureDir(dstRoot, destRel); err != nil {
			return 0, 0, err
		}
		entries, err := os.ReadDir(srcPath)
		if err != nil {
			return 0, 0, err
		}
		for _, entry := range entries {
			f, b, err := copyIntoRoot(dstRoot, filepath.Join(srcPath, entry.Name()), path.Join(destRel, entry.Name()), overwrite)
			if err != nil {
				return files, bytes, err
			}
			files += f
			bytes += b
		}
		_ = dstRoot.Chmod(destRel, info.Mode().Perm())
		return files, bytes, nil

	case info.Mode().IsRegular():
		if existing, statErr := dstRoot.Lstat(destRel); statErr == nil {
			if existing.Mode()&fs.ModeSymlink != 0 {
				return 0, 0, fmt.Errorf("destination %s is a symbolic link", destRel)
			}
			if !overwrite {
				return 0, 0, fmt.Errorf("destination %s already exists (enable overwrite to replace)", destRel)
			}
			if err := dstRoot.Remove(destRel); err != nil {
				return 0, 0, err
			}
		}
		in, err := os.Open(srcPath)
		if err != nil {
			return 0, 0, err
		}
		defer in.Close()
		out, err := dstRoot.OpenFile(destRel, os.O_WRONLY|os.O_CREATE|os.O_EXCL|noFollow, 0o600)
		if err != nil {
			return 0, 0, err
		}
		n, copyErr := io.Copy(out, in)
		closeErr := out.Close()
		if copyErr != nil {
			return 0, 0, copyErr
		}
		if closeErr != nil {
			return 0, 0, closeErr
		}
		_ = dstRoot.Chmod(destRel, info.Mode().Perm())
		_ = dstRoot.Chtimes(destRel, info.ModTime(), info.ModTime())
		if asRoot {
			if st, ok := info.Sys().(*syscall.Stat_t); ok {
				_ = dstRoot.Lchown(destRel, int(st.Uid), int(st.Gid))
			}
		}
		return 1, n, nil

	case info.Mode()&fs.ModeSymlink != 0:
		target, err := os.Readlink(srcPath)
		if err != nil {
			return 0, 0, err
		}
		if _, statErr := dstRoot.Lstat(destRel); statErr == nil {
			if !overwrite {
				return 0, 0, fmt.Errorf("destination %s already exists (enable overwrite to replace)", destRel)
			}
			if err := dstRoot.Remove(destRel); err != nil {
				return 0, 0, err
			}
		}
		if err := dstRoot.Symlink(target, destRel); err != nil {
			return 0, 0, err
		}
		return 0, 0, nil

	default:
		// Skip sockets, devices, and fifos.
		return 0, 0, nil
	}
}

func ensureSafeParents(dstRoot *os.Root, destRel string) error {
	parent := path.Dir(destRel)
	if parent == "." || parent == "" {
		return nil
	}
	cur := ""
	for _, seg := range strings.Split(parent, "/") {
		if seg == "" || seg == "." || seg == ".." {
			return fmt.Errorf("invalid destination segment %q", seg)
		}
		if cur == "" {
			cur = seg
		} else {
			cur = cur + "/" + seg
		}
		if err := ensureDir(dstRoot, cur); err != nil {
			return err
		}
	}
	return nil
}

func ensureDir(dstRoot *os.Root, rel string) error {
	fi, err := dstRoot.Lstat(rel)
	if errors.Is(err, fs.ErrNotExist) {
		return dstRoot.Mkdir(rel, 0o755)
	}
	if err != nil {
		return err
	}
	if fi.Mode()&fs.ModeSymlink != 0 {
		return fmt.Errorf("%s is a symbolic link", rel)
	}
	if !fi.IsDir() {
		return fmt.Errorf("%s is not a directory", rel)
	}
	return nil
}
