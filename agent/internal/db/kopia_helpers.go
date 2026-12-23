package db

import (
	"context"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/docker"
)

// LockInstance serializes commands touching an instance and returns its unlock function.
func (db *DB) LockInstance(id string) func() {
	return db.lock(id)
}

// ValidateTarget checks instance, engine, and (for SQL) database identifier syntax.
func ValidateTarget(instance, engine, database string) error {
	if err := checkID("instance", instance); err != nil {
		return err
	}
	if err := checkEngine(engine); err != nil {
		return err
	}
	if !isKeyValue(engine) {
		if err := checkIdent("database", database); err != nil {
			return err
		}
	}
	return nil
}

// ValidateOwner validates a PostgreSQL owner role identifier when set.
func ValidateOwner(engine, owner string) error {
	if engine == "postgres" && owner != "" {
		return checkIdent("owner", owner)
	}
	return nil
}

// TableCounts records row counts per table (Redis/Valkey: keys per logical database) on an instance.
func (db *DB) TableCounts(ctx context.Context, instance, engine, database string) (map[string]int64, error) {
	return db.containerCounts(ctx, Container(instance), engine, database)
}

// DumpLogical streams `forest-db backup logical` into w. For PostgreSQL when uncompressed is true, it passes
// --uncompressed so Kopia can deduplicate unchanged data; if the container's older forest-db rejects that flag (exit 2),
// it automatically retries without --uncompressed.
func (db *DB) DumpLogical(ctx context.Context, instance, engine, database string, uncompressed bool, w io.Writer) (format string, rdb string, err error) {
	if err := ValidateTarget(instance, engine, database); err != nil {
		return "", "", err
	}
	run := func(useUncompressed bool) (string, string, int64, error) {
		args := []string{"backup", "logical", "--out", "-"}
		if !isKeyValue(engine) {
			args = []string{"backup", "logical", "--database", database, "--out", "-"}
		}
		if useUncompressed && engine == "postgres" {
			args = append(args, "--uncompressed")
		}
		cw := &countingWriter{w: w}
		var head headWriter
		var out io.Writer = cw
		if isKeyValue(engine) {
			out = io.MultiWriter(cw, &head)
		}
		_, stderr, err := db.exec(ctx, instance, nil, out, nil, args...)
		if err != nil {
			return "", stderr, cw.n, err
		}
		var r struct {
			Format string `json:"format"`
		}
		if err := streamResult(stderr, &r); err != nil {
			return "", stderr, cw.n, err
		}
		return r.Format, head.rdb(), cw.n, nil
	}

	if isKeyValue(engine) {
		format, rdb, _, err = run(false)
		return format, rdb, err
	}
	useUncompressed := uncompressed && engine == "postgres"
	var firstStderr string
	var wrote int64
	format, _, wrote, err = run(useUncompressed)
	if err != nil {
		firstStderr = err.Error()
	}
	if err != nil && useUncompressed && isUnknownUncompressedFlag(err, firstStderr) && wrote == 0 {
		// Older DB images reject --uncompressed before writing any bytes to stdout.
		var retryStderr string
		format, _, _, err = run(false)
		if err != nil {
			retryStderr = err.Error()
			return "", "", fmt.Errorf("dump %s: %w (%s)", database, err, lastLines(retryStderr, 3))
		}
		return format, "", nil
	}
	if err != nil {
		return "", "", fmt.Errorf("dump %s: %w", database, err)
	}
	return format, "", nil
}

func isUnknownUncompressedFlag(err error, stderr string) bool {
	msg := err.Error() + "\n" + stderr
	return strings.Contains(msg, "exit 2:") && strings.Contains(msg, "uncompressed")
}

// RestoreLogicalStream loads a plaintext dump stream from r directly into container (or the instance's container when
// container is empty). PostgreSQL uses --swap when swap is true; Redis/Valkey restarts the container cleanly.
func (db *DB) RestoreLogicalStream(ctx context.Context, instance, engine, database, owner string, swap bool, r io.Reader, st commands.Stream) (int64, error) {
	if err := ValidateTarget(instance, engine, database); err != nil {
		return 0, err
	}
	if err := ValidateOwner(engine, owner); err != nil {
		return 0, err
	}
	return db.restoreStreamInto(ctx, Container(instance), engine, database, owner, swap, r, st)
}

func (db *DB) restoreStreamInto(ctx context.Context, container, engine, database, owner string, swap bool, r io.Reader, st commands.Stream) (int64, error) {
	cw := &countingWriter{w: nil}
	tr := io.TeeReader(r, countOnlyWriter{cw})
	if isKeyValue(engine) {
		err := db.restoreKeyValue(ctx, container, tr, st)
		return cw.n, err
	}
	args := []string{"restore", "logical", "--database", database, "--in", "-"}
	if engine == "postgres" {
		if swap {
			args = append(args, "--swap")
		}
		if owner != "" {
			args = append(args, "--owner", owner)
		}
	}
	if engine != "postgres" || !swap {
		if _, _, err := db.execIn(ctx, container, nil, nil, nil, "database", "create", "--name", database); err != nil {
			return cw.n, err
		}
	}
	if _, _, err := db.execIn(ctx, container, tr, st.Stdout(), nil, args...); err != nil {
		return cw.n, fmt.Errorf("restore into %s: %w", database, err)
	}
	return cw.n, nil
}

type countOnlyWriter struct{ c *countingWriter }

func (w countOnlyWriter) Write(p []byte) (int, error) {
	w.c.n += int64(len(p))
	return len(p), nil
}

// DrillSpec describes a throwaway restore drill container and its checks without assuming an FKB1 source.
type DrillSpec struct {
	Drill             string
	Instance          DrillInstance
	Database          string
	UncompressedBytes int64
	Checks            DrillChecks
	RegistryAuth      *docker.Auth
}

// Validate checks a DrillSpec.
func (p DrillSpec) Validate() error {
	if err := checkID("drill", p.Drill); err != nil {
		return err
	}
	if err := checkEngine(p.Instance.Engine); err != nil {
		return err
	}
	if !versionRe.MatchString(p.Instance.Version) {
		return payloadErr("invalid instance.version %q", p.Instance.Version)
	}
	if p.Instance.Image == "" || strings.ContainsAny(p.Instance.Image, " \t\n@") {
		return payloadErr("invalid instance.image %q", p.Instance.Image)
	}
	if !digestRe.MatchString(p.Instance.Digest) {
		return payloadErr("instance.digest: a pinned sha256 digest is required")
	}
	if p.Instance.MemoryBytes < 32<<20 {
		return payloadErr("instance.memory_bytes must be at least 32 MiB")
	}
	if p.Instance.CPUs < 0 || p.Instance.CPUs > 64 {
		return payloadErr("instance.cpus must be between 0 and 64")
	}
	if !isKeyValue(p.Instance.Engine) {
		if err := checkIdent("database", p.Database); err != nil {
			return err
		}
	} else if p.Checks.Query != "" {
		return payloadErr("checks.query: Redis / Valkey have no check query")
	}
	if p.UncompressedBytes < 0 || p.Checks.TolerancePercent < 0 || p.Checks.TolerancePercent > 100 {
		return payloadErr("sizes and the tolerance must be positive (tolerance at most 100)")
	}
	return nil
}

// RunDrillFromStream runs the standard throwaway container restore drill using a plaintext stream supplied by open.
// verify (optional) runs before the stream is loaded so corrupted snapshots fail before touching the engine.
func (db *DB) RunDrillFromStream(
	ctx context.Context,
	p DrillSpec,
	verify func(ctx context.Context) error,
	open func(ctx context.Context) (io.ReadCloser, func() error, error),
	st commands.Stream,
) (DrillResult, error) {
	start := time.Now()
	if err := p.Validate(); err != nil {
		return DrillResult{}, err
	}
	res := DrillResult{Status: "passed", Checks: []DrillCheck{}}
	dp := DrillPayload{
		Drill:             p.Drill,
		Instance:          p.Instance,
		Database:          p.Database,
		UncompressedBytes: p.UncompressedBytes,
		Checks:            p.Checks,
		RegistryAuth:      p.RegistryAuth,
	}
	if reason := db.drillRoom(dp); reason != "" {
		res.Status, res.Reason = "skipped", reason
		fmt.Fprintf(st.Stdout(), "drill skipped: %s\n", reason)
		return res, nil
	}
	name := drillContainer(p.Drill)
	spec := InstanceSpec{ID: p.Drill, Engine: p.Instance.Engine, Version: p.Instance.Version, Image: p.Instance.Image, Digest: p.Instance.Digest}
	if _, err := db.ensureImage(ctx, spec, p.RegistryAuth, st); err != nil {
		return DrillResult{}, err
	}
	dir := db.d.FS.P(filepath.Join(db.d.DrillRoot, p.Drill))
	secrets := db.d.FS.P(filepath.Join(db.d.SecretsDir, name))
	defer func() {
		cctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 2*time.Minute)
		defer cancel()
		if err := db.d.Docker.ContainerRemove(cctx, name); err != nil {
			fmt.Fprintf(st.Stderr(), "removing %s: %v\n", name, err)
		}
		_ = os.Chmod(secrets, 0o700)
		_ = os.RemoveAll(secrets)
		if err := os.RemoveAll(dir); err != nil {
			fmt.Fprintf(st.Stderr(), "removing %s: %v\n", dir, err)
		}
		fmt.Fprintf(st.Stdout(), "removed %s and its data\n", name)
	}()
	_ = db.d.Docker.ContainerRemove(ctx, name)
	if err := db.prepareDrill(dir, secrets, p.Instance.Engine); err != nil {
		return DrillResult{}, err
	}
	id, err := db.d.Docker.ContainerCreate(ctx, name, db.drillBody(dp, spec, dir, secrets))
	if err != nil {
		return DrillResult{}, err
	}
	if err := db.d.Docker.ContainerStart(ctx, id); err != nil {
		return DrillResult{}, err
	}
	fmt.Fprintf(st.Stdout(), "started %s (%s %s, %d MiB)\n", name, p.Instance.Engine, p.Instance.Version, p.Instance.MemoryBytes>>20)
	if _, err := db.awaitHealthy(ctx, name); err != nil {
		return DrillResult{}, err
	}

	if verify != nil {
		t := time.Now()
		err := verify(ctx)
		res.DownloadMS = time.Since(t).Milliseconds()
		if err != nil {
			res.add("download", false, "%v", err)
			return db.drillDone(res, start, st), nil
		}
	}

	t := time.Now()
	rc, wait, err := open(ctx)
	if err != nil {
		res.add("restore", false, "%v", err)
		return db.drillDone(res, start, st), nil
	}
	n, restoreErr := db.restoreStreamInto(ctx, name, p.Instance.Engine, p.Database, "", false, rc, st)
	_ = rc.Close()
	if wait != nil {
		if werr := wait(); restoreErr == nil {
			restoreErr = werr
		}
	}
	res.RestoreMS = time.Since(t).Milliseconds()
	if restoreErr != nil {
		res.add("restore", false, "%v", restoreErr)
		return db.drillDone(res, start, st), nil
	}
	res.add("restore", true, "%d bytes restored in %s", n, time.Duration(res.RestoreMS)*time.Millisecond)

	counts, err := db.containerCounts(ctx, name, p.Instance.Engine, p.Database)
	if err != nil {
		res.add("tables", false, "counting rows: %v", err)
		return db.drillDone(res, start, st), nil
	}
	tol := p.Checks.TolerancePercent
	if tol == 0 {
		tol = 10
	}
	if isKeyValue(p.Instance.Engine) {
		got := sum(counts)
		res.Tables = got
		res.add("keys", got > 0, "%d keys", got)
		if len(p.Checks.TableCounts) > 0 {
			want := sum(p.Checks.TableCounts)
			res.add("key_count", within(got, want, tol), "%d keys, %d when backed up (±%g%%)", got, want, tol)
		}
	} else {
		res.Tables = int64(len(counts))
		res.add("tables", len(counts) > 0, "%d tables", len(counts))
		if len(p.Checks.TableCounts) > 0 {
			ok, detail := compareLargest(counts, p.Checks.TableCounts, tol, 10)
			res.add("row_counts", ok, "%s", detail)
		}
		if p.Checks.Query != "" {
			rows, err := db.checkQuery(ctx, name, p.Database, p.Checks.Query)
			if err != nil {
				res.add("query", false, "%v", err)
			} else {
				res.add("query", rows > 0, "%d rows", rows)
			}
		}
	}
	return db.drillDone(res, start, st), nil
}
