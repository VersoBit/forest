package kopia

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"strings"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/db"
	"github.com/VersoBit/forest/agent/internal/docker"
	"github.com/VersoBit/forest/agent/internal/runner"
)

// DBBackupPayload is kopia.db.backup.
type DBBackupPayload struct {
	Instance     string     `json:"instance"`
	Engine       string     `json:"engine"`
	Database     string     `json:"database"`
	Kopia        RepoConfig `json:"kopia"`
	SourcePath   string     `json:"source_path"`
	TableCounts  bool       `json:"table_counts,omitempty"`
	Uncompressed *bool      `json:"uncompressed,omitempty"`
}

// Secrets returns sensitive values for log masking.
func (p DBBackupPayload) Secrets() []string { return p.Kopia.Secrets() }

// DBBackupResult is kopia.db.backup's result.
type DBBackupResult struct {
	SnapshotID        string           `json:"snapshot_id"`
	RootID            string           `json:"root_id"`
	SourceHost        string           `json:"source_host"`
	SourcePath        string           `json:"source_path"`
	SizeBytes         int64            `json:"size_bytes"`
	UncompressedBytes int64            `json:"uncompressed_bytes"`
	UploadedBytes     int64            `json:"uploaded_bytes,omitempty"`
	PlaintextSHA256   string           `json:"plaintext_sha256"`
	Format            string           `json:"format"`
	RDB               string           `json:"rdb,omitempty"`
	TableCounts       map[string]int64 `json:"table_counts,omitempty"`
	DurationMS        int64            `json:"duration_ms,omitempty"`
	KopiaVersion      string           `json:"kopia_version,omitempty"`
}

func dumpFilename(engine string) string {
	switch engine {
	case "postgres":
		return "dump.pgdump"
	case "redis", "valkey":
		return "dump.rdb"
	default:
		return "dump.sql"
	}
}

// DBBackup streams `forest-db backup logical` straight into `kopia snapshot create --stdin-file ... -` via an in-memory
// pipe (zero local staging file).
func (s *Service) DBBackup(ctx context.Context, p DBBackupPayload, st commands.Stream) (any, error) {
	start := time.Now()
	if err := db.ValidateTarget(p.Instance, p.Engine, p.Database); err != nil {
		return nil, err
	}
	if !dbSrcPathRe.MatchString(p.SourcePath) {
		return nil, payloadErr("invalid source_path %q", p.SourcePath)
	}
	uncompressed := true
	if p.Uncompressed != nil {
		uncompressed = *p.Uncompressed
	}
	defer s.d.DB.LockInstance(p.Instance)()

	sess, cleanup, err := s.openSession(ctx, p.Kopia, st)
	if err != nil {
		return nil, err
	}
	defer cleanup()

	var counts map[string]int64
	if p.TableCounts {
		if c, err := s.d.DB.TableCounts(ctx, p.Instance, p.Engine, p.Database); err != nil {
			fmt.Fprintf(st.Stderr(), "row counts of %s: %v\n", p.Database, err)
		} else {
			counts = c
		}
	}

	pipeCtx, cancel := context.WithCancel(ctx)
	defer cancel()
	pr, pw := io.Pipe()
	h := sha256.New()
	var plainBytes int64
	var format, rdb string
	var dumpErr error
	dumpDone := make(chan struct{})
	cw := &hashCountWriter{h: h, n: &plainBytes, w: pw}
	go func() {
		defer close(dumpDone)
		format, rdb, dumpErr = s.d.DB.DumpLogical(pipeCtx, p.Instance, p.Engine, p.Database, uncompressed, cw)
		if dumpErr != nil {
			cancel()
		}
		_ = pw.CloseWithError(dumpErr)
	}()

	override := p.Kopia.user() + "@" + p.Kopia.SourceHost + ":" + p.SourcePath
	out, _, snapErr := sess.run(pipeCtx, pr, nil, st.Stderr(),
		"snapshot", "create",
		"--stdin-file", dumpFilename(p.Engine),
		"--override-source", override,
		"--json",
		"-",
	)
	if snapErr != nil {
		cancel()
		_ = pr.CloseWithError(snapErr)
	}
	<-dumpDone
	if dumpErr != nil {
		return nil, fmt.Errorf("kopia db backup %s: %w", p.Database, dumpErr)
	}
	if snapErr != nil {
		return nil, fmt.Errorf("kopia db backup %s: %w", p.Database, snapErr)
	}
	snap, err := parseSnapshotJSON(out)
	if err != nil {
		return nil, err
	}
	plainSum := hex.EncodeToString(h.Sum(nil))
	if format == "" {
		format = dumpFilename(p.Engine)
	}
	fmt.Fprintf(st.Stdout(), "kopia snapshot %s of %s: %d bytes, sha256 %s\n", snap.ID, p.Database, plainBytes, plainSum)
	return DBBackupResult{
		SnapshotID:        snap.ID,
		RootID:            snap.RootEntry.Obj,
		SourceHost:        snap.Source.Host,
		SourcePath:        snap.Source.Path,
		SizeBytes:         snap.RootEntry.Summ.Size,
		UncompressedBytes: plainBytes,
		PlaintextSHA256:   plainSum,
		Format:            format,
		RDB:               rdb,
		TableCounts:       counts,
		DurationMS:        time.Since(start).Milliseconds(),
		KopiaVersion:      p.Kopia.Binary.Version,
	}, nil
}

type hashCountWriter struct {
	h io.Writer
	n *int64
	w io.Writer
}

func (c *hashCountWriter) Write(p []byte) (int, error) {
	n, err := c.w.Write(p)
	if n > 0 {
		_, _ = c.h.Write(p[:n])
		*c.n += int64(n)
	}
	return n, err
}

// DBRestorePayload is kopia.db.restore.
type DBRestorePayload struct {
	Instance        string     `json:"instance"`
	Engine          string     `json:"engine"`
	Database        string     `json:"database"`
	Kopia           RepoConfig `json:"kopia"`
	RootID          string     `json:"root_id"`
	Filename        string     `json:"filename,omitempty"`
	PlaintextSHA256 string     `json:"plaintext_sha256,omitempty"`
	Owner           string     `json:"owner,omitempty"`
}

// Secrets returns sensitive values for log masking.
func (p DBRestorePayload) Secrets() []string { return p.Kopia.Secrets() }

// DBRestore verifies a snapshot's SHA-256 (when recorded) via `kopia show` and streams it straight into the target
// database/keystore.
func (s *Service) DBRestore(ctx context.Context, p DBRestorePayload, st commands.Stream) (any, error) {
	start := time.Now()
	if err := db.ValidateTarget(p.Instance, p.Engine, p.Database); err != nil {
		return nil, err
	}
	if err := db.ValidateOwner(p.Engine, p.Owner); err != nil {
		return nil, err
	}
	if !kopiaRootIDRe.MatchString(p.RootID) {
		return nil, payloadErr("invalid root_id %q", p.RootID)
	}
	if p.PlaintextSHA256 != "" && !sha256Re.MatchString(strings.ToLower(p.PlaintextSHA256)) {
		return nil, payloadErr("invalid plaintext_sha256")
	}
	target, err := dbShowTarget(p.RootID, p.Filename, p.Engine)
	if err != nil {
		return nil, err
	}
	defer s.d.DB.LockInstance(p.Instance)()

	sess, cleanup, err := s.openSession(ctx, p.Kopia, st)
	if err != nil {
		return nil, err
	}
	defer cleanup()

	if p.PlaintextSHA256 != "" {
		if err := sess.verifyShowSHA256(ctx, target, strings.ToLower(p.PlaintextSHA256)); err != nil {
			return nil, err
		}
		fmt.Fprintf(st.Stdout(), "kopia snapshot verified (sha256 %s)\n", strings.ToLower(p.PlaintextSHA256))
	}

	rc, wait, err := sess.openShow(ctx, target)
	if err != nil {
		return nil, err
	}
	n, restoreErr := s.d.DB.RestoreLogicalStream(ctx, p.Instance, p.Engine, p.Database, p.Owner, true, rc, st)
	_ = rc.Close()
	if werr := wait(); restoreErr == nil {
		restoreErr = werr
	}
	if restoreErr != nil {
		return nil, restoreErr
	}
	return db.RestoreResult{Bytes: n, DurationMS: time.Since(start).Milliseconds()}, nil
}

// DBDrillPayload is kopia.db.drill.
type DBDrillPayload struct {
	Drill             string           `json:"drill"`
	Instance          db.DrillInstance `json:"instance"`
	Database          string           `json:"database"`
	Kopia             RepoConfig       `json:"kopia"`
	RootID            string           `json:"root_id"`
	Filename          string           `json:"filename,omitempty"`
	PlaintextSHA256   string           `json:"plaintext_sha256,omitempty"`
	UncompressedBytes int64            `json:"uncompressed_bytes,omitempty"`
	Checks            db.DrillChecks   `json:"checks"`
	RegistryAuth      *docker.Auth     `json:"registry_auth,omitempty"`
}

// Secrets returns sensitive values for log masking.
func (p DBDrillPayload) Secrets() []string {
	out := p.Kopia.Secrets()
	if p.RegistryAuth != nil && p.RegistryAuth.Password != "" {
		out = append(out, p.RegistryAuth.Password)
	}
	return out
}

// DBDrill runs a throwaway restore drill of a Kopia database or keystore snapshot.
func (s *Service) DBDrill(ctx context.Context, p DBDrillPayload, st commands.Stream) (any, error) {
	if !kopiaRootIDRe.MatchString(p.RootID) {
		return nil, payloadErr("invalid root_id %q", p.RootID)
	}
	if p.PlaintextSHA256 != "" && !sha256Re.MatchString(strings.ToLower(p.PlaintextSHA256)) {
		return nil, payloadErr("invalid plaintext_sha256")
	}
	target, err := dbShowTarget(p.RootID, p.Filename, p.Instance.Engine)
	if err != nil {
		return nil, err
	}
	spec := db.DrillSpec{
		Drill:             p.Drill,
		Instance:          p.Instance,
		Database:          p.Database,
		UncompressedBytes: p.UncompressedBytes,
		Checks:            p.Checks,
		RegistryAuth:      p.RegistryAuth,
	}
	if err := spec.Validate(); err != nil {
		return nil, err
	}
	sess, cleanup, err := s.openSession(ctx, p.Kopia, st)
	if err != nil {
		return nil, err
	}
	defer cleanup()

	var verifyFn func(context.Context) error
	if p.PlaintextSHA256 != "" {
		want := strings.ToLower(p.PlaintextSHA256)
		verifyFn = func(vctx context.Context) error {
			return sess.verifyShowSHA256(vctx, target, want)
		}
	}
	return s.d.DB.RunDrillFromStream(ctx, spec, verifyFn, func(octx context.Context) (io.ReadCloser, func() error, error) {
		return sess.openShow(octx, target)
	}, st)
}

func dbShowTarget(rootID, filename, engine string) (string, error) {
	name := strings.TrimSpace(filename)
	if name == "" {
		name = dumpFilename(engine)
	}
	rel, err := cleanRelPath(name)
	if err != nil || strings.Contains(rel, "/") {
		return "", payloadErr("invalid filename %q", filename)
	}
	return rootID + "/" + rel, nil
}

func (sess *session) verifyShowSHA256(ctx context.Context, target, want string) error {
	rc, wait, err := sess.openShow(ctx, target)
	if err != nil {
		return err
	}
	got, _, hashErr := hashAndCount(rc)
	_ = rc.Close()
	werr := wait()
	if hashErr != nil {
		return fmt.Errorf("verify snapshot %s: %w", target, hashErr)
	}
	if werr != nil {
		return fmt.Errorf("verify snapshot %s: %w", target, werr)
	}
	if got != want {
		return fmt.Errorf("snapshot sha256 mismatch: got %s, want %s", got, want)
	}
	return nil
}

func (sess *session) openShow(ctx context.Context, target string) (io.ReadCloser, func() error, error) {
	pipeCtx, cancel := context.WithCancel(ctx)
	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() {
		_, _, err := sess.run(pipeCtx, nil, pw, nil, "show", target)
		_ = pw.CloseWithError(err)
		done <- err
	}()
	var once bool
	wait := func() error {
		if once {
			return nil
		}
		once = true
		cancel()
		return <-done
	}
	return pr, wait, nil
}

var _ = runner.Cmd{}
