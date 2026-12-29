package volumes

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/VersoBit/forest/agent/internal/backupcrypt"
	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/drillutil"
)

// DrillPayload is volume.drill: restore a snapshot into a scratch directory next to the volumes, compare it with
// what the snapshot recorded, delete it.
type DrillPayload struct {
	Drill             string                 `json:"drill"`
	Source            Location               `json:"source"`
	SHA256            string                 `json:"sha256"`
	PlaintextSHA256   string                 `json:"plaintext_sha256,omitempty"`
	ArchiveBytes      int64                  `json:"archive_bytes,omitempty"`
	UncompressedBytes int64                  `json:"uncompressed_bytes,omitempty"`
	Encryption        backupcrypt.Encryption `json:"encryption"`
	Checks            DrillChecks            `json:"checks"`
}

// DrillChecks: the restored file count must be within TolerancePercent (default 10) of the snapshot's recorded one.
// The content itself is checked against the snapshot's authenticated SHA-256 (plaintext_sha256).
type DrillChecks struct {
	Files            int64   `json:"files,omitempty"`
	TolerancePercent float64 `json:"tolerance_percent,omitempty"`
}

// Secrets are the payload's secret values (masked in output).
func (p DrillPayload) Secrets() []string { return p.Encryption.Secrets() }

// DrillCheck is one check's outcome.
type DrillCheck = drillutil.Check

// DrillResult is volume.drill's result (the shape of db.drill's).
type DrillResult struct {
	Status     string       `json:"status"`
	Reason     string       `json:"reason,omitempty"`
	Checks     []DrillCheck `json:"checks"`
	DownloadMS int64        `json:"download_ms"`
	RestoreMS  int64        `json:"restore_ms"`
	DurationMS int64        `json:"duration_ms"`
	Files      int64        `json:"files"`
	Bytes      int64        `json:"bytes"`
}

func (r *DrillResult) add(name string, passed bool, format string, a ...any) {
	drillutil.Add(&r.Checks, &r.Status, name, passed, format, a...)
}

// Drill runs a volume restore drill. The scratch directory (<root>/.drills/<id>) is removed whatever happens.
func (s *Service) Drill(ctx context.Context, p DrillPayload, st commands.Stream) (any, error) {
	start := time.Now()
	if !idRe.MatchString(p.Drill) {
		return nil, commands.PayloadErrorf("invalid drill id %q", p.Drill)
	}
	if p.Source.Kind != "url" || !strings.HasPrefix(p.Source.URL, "https://") {
		return nil, commands.PayloadErrorf("source must be an https url")
	}
	if !validSHA256(p.SHA256) {
		return nil, commands.PayloadErrorf("invalid sha256")
	}
	if p.ArchiveBytes < 0 || p.UncompressedBytes < 0 || p.Checks.TolerancePercent < 0 || p.Checks.TolerancePercent > 100 {
		return nil, commands.PayloadErrorf("sizes and the tolerance must be positive (tolerance at most 100)")
	}
	if err := p.Encryption.Check(false); err != nil {
		return nil, &commands.PayloadError{Err: err}
	}
	res := DrillResult{Status: "passed", Checks: []DrillCheck{}}
	done := func() (any, error) {
		drillutil.Done(res.Status, res.Checks, start, &res.DurationMS, st.Stdout())
		return res, nil
	}

	// Room for the download (staging) and the unpacked data (scratch, on the volumes' filesystem).
	need := p.ArchiveBytes
	if need == 0 {
		need = p.UncompressedBytes
	}
	dir, err := s.staging(need)
	if err != nil {
		res.Status, res.Reason = "skipped", err.Error()
		return done()
	}
	scratchRel := filepath.Join(s.d.Root, ".drills", p.Drill)
	if err := s.room(s.d.FS.P(s.d.Root), p.UncompressedBytes, "the drill's scratch directory"); err != nil {
		res.Status, res.Reason = "skipped", err.Error()
		return done()
	}
	scratch := s.d.FS.P(scratchRel)
	defer func() {
		if err := os.RemoveAll(scratch); err != nil {
			fmt.Fprintf(st.Stderr(), "removing %s: %v\n", scratchRel, err)
		}
	}()
	_ = os.RemoveAll(scratch) // a leftover of an interrupted drill
	if err := os.MkdirAll(scratch, 0o700); err != nil {
		return nil, err
	}
	root, err := os.OpenRoot(scratch)
	if err != nil {
		return nil, err
	}
	defer root.Close()

	t := time.Now()
	file, err := s.fetch(ctx, dir, p.Source, p.SHA256, p.ArchiveBytes)
	res.DownloadMS = time.Since(t).Milliseconds()
	if err != nil {
		res.add("download", false, "%v", err)
		return done()
	}
	defer os.Remove(file)
	t = time.Now()
	stats, err := unpack(ctx, root, file, p.Encryption, p.PlaintextSHA256, p.UncompressedBytes)
	res.RestoreMS = time.Since(t).Milliseconds()
	if err != nil {
		res.add("restore", false, "%v", err)
		return done()
	}
	res.Files, res.Bytes = stats.files, stats.bytes
	res.add("restore", true, "%d files, %d bytes restored in %s", stats.files, stats.bytes, time.Duration(res.RestoreMS)*time.Millisecond)
	tol := p.Checks.TolerancePercent
	if tol == 0 {
		tol = 10
	}
	if p.Checks.Files > 0 {
		res.add("files", drillutil.Within(stats.files, p.Checks.Files, tol), "%d files, %d in the snapshot (±%g%%)", stats.files, p.Checks.Files, tol)
	}
	return done()
}

// SweepDrills removes scratch directories (<root>/.drills/<id>) interrupted drills left behind, older than maxAge.
func (s *Service) SweepDrills(maxAge time.Duration) int {
	dir := s.d.FS.P(filepath.Join(s.d.Root, ".drills"))
	entries, err := os.ReadDir(dir)
	if err != nil {
		return 0
	}
	cutoff := time.Now().Add(-maxAge)
	n := 0
	for _, e := range entries {
		if info, err := e.Info(); err == nil && info.ModTime().Before(cutoff) && os.RemoveAll(filepath.Join(dir, e.Name())) == nil {
			n++
		}
	}
	return n
}
