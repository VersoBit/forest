package kopia

import (
	"bytes"
	"context"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/db"
	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/system"
	"github.com/VersoBit/forest/agent/internal/volumes"
)

// TestRealKopiaRoundTrip runs against a real Kopia binary when FOREST_KOPIA_BIN is set, using a disposable filesystem
// repository for the connect step while executing the exact real kopia CLI commands for backup, browse, full restore,
// granular path restore, drill, and stdin database dump round-trip.
func TestRealKopiaRoundTrip(t *testing.T) {
	kopiaBin := os.Getenv("FOREST_KOPIA_BIN")
	if kopiaBin == "" {
		t.Skip("FOREST_KOPIA_BIN not set")
	}
	root := t.TempDir()
	repoDir := filepath.Join(t.TempDir(), "repo")
	if err := os.MkdirAll(repoDir, 0o700); err != nil {
		t.Fatal(err)
	}
	destBin := filepath.Join(root, "usr/local/bin/kopia")
	if err := os.MkdirAll(filepath.Dir(destBin), 0o755); err != nil {
		t.Fatal(err)
	}
	rawBin, err := os.ReadFile(kopiaBin)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(destBin, rawBin, 0o755); err != nil {
		t.Fatal(err)
	}
	binSum, err := system.FileSHA256(destBin)
	if err != nil {
		t.Fatal(err)
	}
	_ = os.MkdirAll(filepath.Join(root, "etc/forest"), 0o755)
	_ = os.WriteFile(filepath.Join(root, "etc/forest/kopia.version"), []byte("0.23.1 "+binSum+"\n"), 0o644)

	// Prepare a shared_path volume under /srv/forest/sites/demo/shared/uploads.
	volID := "01j9z8y7x6w5v4t3s2r1q0p9nb"
	volPath := "/srv/forest/sites/demo/shared/uploads"
	realVol := filepath.Join(root, strings.TrimPrefix(volPath, "/"))
	_ = os.MkdirAll(filepath.Join(realVol, "nested"), 0o755)
	_ = os.WriteFile(filepath.Join(realVol, "hello.txt"), []byte("hello-world"), 0o644)
	_ = os.WriteFile(filepath.Join(realVol, "nested/data.txt"), []byte("nested-payload"), 0o644)

	var restoredDump []byte
	execRun := runner.Exec{}
	hybridRunner := runnerFunc(func(ctx context.Context, c runner.Cmd) (runner.Result, error) {
		if c.Name == "docker" {
			// Fake forest-db inside container for DB backup & restore round-trip.
			if slices.Contains(c.Args, "backup") {
				payload := []byte("PGDMP-real-kopia-roundtrip-data")
				_, _ = c.Stdout.Write(payload)
				_, _ = c.Stderr.Write([]byte(`forest-db-result: {"format":"pg_dump-custom","bytes":31}` + "\n"))
				return runner.Result{ExitCode: 0}, nil
			}
			if slices.Contains(c.Args, "restore") {
				b, err := io.ReadAll(c.Stdin)
				restoredDump = b
				return runner.Result{ExitCode: 0}, err
			}
			return runner.Result{ExitCode: 0}, nil
		}
		return execRun.Run(ctx, c)
	})

	repo := newTestRepo("https://cp.example.com/install/kopia/kopia-linux-amd64", binSum, "binary")
	first := true
	dbs := db.New(db.Deps{Runner: hybridRunner, FS: hostfs.FS{Root: root}})
	vols := volumes.New(volumes.Deps{Runner: hybridRunner, FS: hostfs.FS{Root: root}, Root: "/var/lib/forest/volumes", SitesRoot: "/srv/forest/sites"})
	svc := New(Deps{
		Runner: hybridRunner, FS: hostfs.FS{Root: root}, DB: dbs, Volumes: vols,
		RunDir: "/run/forest", StateDir: "/var/lib/forest",
		ConnectOverride: func(ctx context.Context, s *session, _ commands.Stream) error {
			action := "connect"
			if first {
				action = "create"
				first = false
			}
			_, err := execRun.Run(ctx, runner.Cmd{
				Name: s.bin,
				Args: []string{
					"repository", action, "filesystem",
					"--path", repoDir,
					"--config-file", s.configFile,
					"--cache-directory", s.cacheDir,
					"--no-persist-credentials",
					"--no-check-for-updates",
					"--disable-file-logging",
					"--disable-content-log",
					"--override-hostname", s.repo.SourceHost,
					"--override-username", s.repo.user(),
				},
				Env: s.env,
			})
			return err
		},
	})

	st := &testStream{}
	// 1. Volume backup.
	vbResAny, err := svc.VolumeBackup(context.Background(), VolumeBackupPayload{
		Volume:     volumes.Ref{ID: volID, Kind: volumes.KindSharedPath, Path: volPath},
		Kopia:      repo,
		SourcePath: "/forest/volume/" + volID,
	}, st)
	if err != nil {
		t.Fatalf("VolumeBackup: %v", err)
	}
	vbRes := vbResAny.(VolumeBackupResult)
	if vbRes.Files != 2 || vbRes.SnapshotID == "" || vbRes.RootID == "" {
		t.Fatalf("unexpected volume backup result: %+v", vbRes)
	}

	// 2. Volume granular path restore (delete nested/data.txt, then restore it).
	_ = os.Remove(filepath.Join(realVol, "nested/data.txt"))
	vrAny, err := svc.VolumeRestore(context.Background(), VolumeRestorePayload{
		Mode:   "paths",
		Volume: volumes.Ref{ID: volID, Kind: volumes.KindSharedPath, Path: volPath},
		Kopia:  repo,
		RootID: vbRes.RootID,
		Paths:  []string{"nested/data.txt"},
	}, st)
	if err != nil {
		t.Fatalf("VolumeRestore paths: %v", err)
	}
	if vrAny.(VolumeRestoreResult).Files != 1 {
		t.Fatalf("unexpected restore result: %+v", vrAny)
	}
	gotNested, err := os.ReadFile(filepath.Join(realVol, "nested/data.txt"))
	if err != nil || string(gotNested) != "nested-payload" {
		t.Fatalf("restored nested file mismatch: %q err=%v", gotNested, err)
	}

	// 3. Volume restore drill.
	vdAny, err := svc.VolumeDrill(context.Background(), VolumeDrillPayload{
		Drill:  "01hzydrill0000000000000001",
		Kopia:  repo,
		RootID: vbRes.RootID,
		Checks: volumes.DrillChecks{Files: 2, TolerancePercent: 10},
	}, st)
	if err != nil {
		t.Fatalf("VolumeDrill: %v", err)
	}
	if vdAny.(volumes.DrillResult).Status != "passed" {
		t.Fatalf("volume drill failed: %+v", vdAny)
	}

	// 4. DB stdin backup + SHA-256 verified restore round-trip.
	dbAny, err := svc.DBBackup(context.Background(), DBBackupPayload{
		Instance:   "01hzyinst00000000000000001",
		Engine:     "postgres",
		Database:   "shop",
		Kopia:      repo,
		SourcePath: "/forest/db/01hzyinst00000000000000001/shop",
	}, st)
	if err != nil {
		t.Fatalf("DBBackup: %v", err)
	}
	dbRes := dbAny.(DBBackupResult)
	if dbRes.PlaintextSHA256 != shaHex([]byte("PGDMP-real-kopia-roundtrip-data")) {
		t.Fatalf("unexpected db backup result: %+v", dbRes)
	}
	if _, err := svc.DBRestore(context.Background(), DBRestorePayload{
		Instance:        "01hzyinst00000000000000001",
		Engine:          "postgres",
		Database:        "shop",
		Kopia:           repo,
		RootID:          dbRes.RootID,
		Filename:        "dump.pgdump",
		PlaintextSHA256: dbRes.PlaintextSHA256,
	}, st); err != nil {
		t.Fatalf("DBRestore: %v", err)
	}
	if !bytes.Equal(restoredDump, []byte("PGDMP-real-kopia-roundtrip-data")) {
		t.Fatalf("restored dump mismatch: %q", restoredDump)
	}
}

type runnerFunc func(ctx context.Context, c runner.Cmd) (runner.Result, error)

func (f runnerFunc) Run(ctx context.Context, c runner.Cmd) (runner.Result, error) {
	return f(ctx, c)
}
