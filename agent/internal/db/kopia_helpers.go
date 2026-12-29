package db

import (
	"context"
	"fmt"
	"io"
	"strings"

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
	if err := validateDrill(p.Drill, p.Instance, p.Database, p.Checks); err != nil {
		return err
	}
	return validateDrillSizes(0, p.UncompressedBytes, p.Checks.TolerancePercent)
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
	if err := p.Validate(); err != nil {
		return DrillResult{}, err
	}
	return db.runDrill(ctx, p, 0, drillSource{verify: verify, open: open}, st)
}
