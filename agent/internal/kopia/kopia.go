// Package kopia implements the kopia.* commands for per-organization direct-to-S3 Kopia backups of volumes, SQL
// databases, and Redis/Valkey keystores. Credentials and the repository password arrive only per command payload, are
// passed to kopia solely via environment variables, and live on a tmpfs config directory deleted before returning.
package kopia

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/db"
	"github.com/VersoBit/forest/agent/internal/hostfs"
	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/system"
	"github.com/VersoBit/forest/agent/internal/volumes"
)

const (
	DefaultBinaryPath = "/usr/local/bin/kopia"
	DefaultMarkerPath = "/etc/forest/kopia.version"
	maxBinaryBytes    = 256 << 20
	cacheSizeMB       = "64"
)

var (
	idRe          = regexp.MustCompile(`^[0-9a-z]{26}$`)
	versionRe     = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+$`)
	sha256Re      = regexp.MustCompile(`^[a-f0-9]{64}$`)
	bucketRe      = regexp.MustCompile(`^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$`)
	sourceHostRe  = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,127}$`)
	sourceUserRe  = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,63}$`)
	volSrcPathRe  = regexp.MustCompile(`^/forest/volume/[0-9a-z]{26}$`)
	dbSrcPathRe   = regexp.MustCompile(`^/forest/db/[0-9a-z]{26}/[A-Za-z0-9_.-]+$`)
	kopiaRootIDRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.:-]{0,255}$`)
)

// BinarySpec tells the agent where to obtain the pinned Kopia binary and how to verify it.
type BinarySpec struct {
	Version string `json:"version"`
	URL     string `json:"url"`
	SHA256  string `json:"sha256"`
	Format  string `json:"format"` // binary | tar.gz
}

// RepoConfig describes an ephemeral S3 Kopia repository connection.
type RepoConfig struct {
	Endpoint        string     `json:"endpoint"`
	Region          string     `json:"region,omitempty"`
	Bucket          string     `json:"bucket"`
	Prefix          string     `json:"prefix,omitempty"`
	DisableTLS      bool       `json:"disable_tls,omitempty"`
	AccessKeyID     string     `json:"access_key_id"`
	SecretAccessKey string     `json:"secret_access_key"`
	Password        string     `json:"password"`
	SourceHost      string     `json:"source_host"`
	SourceUser      string     `json:"source_user,omitempty"`
	Binary          BinarySpec `json:"binary"`
}

// Secrets returns all sensitive fields for log/output redaction.
func (r RepoConfig) Secrets() []string {
	out := make([]string, 0, 3)
	for _, s := range []string{r.AccessKeyID, r.SecretAccessKey, r.Password} {
		if s != "" {
			out = append(out, s)
		}
	}
	return out
}

func (r RepoConfig) user() string {
	if r.SourceUser != "" {
		return r.SourceUser
	}
	return "forest"
}

func (r RepoConfig) validate() error {
	if strings.TrimSpace(r.Endpoint) == "" || strings.Contains(r.Endpoint, "://") || len(r.Endpoint) > 255 {
		return payloadErr("kopia.endpoint must be host[:port] without scheme")
	}
	if !bucketRe.MatchString(r.Bucket) {
		return payloadErr("invalid kopia.bucket %q", r.Bucket)
	}
	if len(r.Region) > 64 {
		return payloadErr("invalid kopia.region")
	}
	if len(r.Prefix) > 256 || strings.ContainsRune(r.Prefix, 0) {
		return payloadErr("invalid kopia.prefix")
	}
	if r.AccessKeyID == "" || r.SecretAccessKey == "" || len(r.Password) < 16 {
		return payloadErr("kopia credentials and repository password (>=16 chars) are required")
	}
	if !sourceHostRe.MatchString(r.SourceHost) {
		return payloadErr("invalid kopia.source_host %q", r.SourceHost)
	}
	if !sourceUserRe.MatchString(r.user()) {
		return payloadErr("invalid kopia.source_user %q", r.user())
	}
	if !versionRe.MatchString(r.Binary.Version) {
		return payloadErr("invalid kopia.binary.version %q", r.Binary.Version)
	}
	if !sha256Re.MatchString(r.Binary.SHA256) {
		return payloadErr("invalid kopia.binary.sha256")
	}
	if r.Binary.Format != "binary" && r.Binary.Format != "tar.gz" {
		return payloadErr("invalid kopia.binary.format %q", r.Binary.Format)
	}
	if !strings.HasPrefix(r.Binary.URL, "https://") {
		return payloadErr("kopia.binary.url must use https")
	}
	return nil
}

// Deps are the dependencies of the kopia.* command executors.
type Deps struct {
	Runner   runner.Runner
	FS       hostfs.FS
	HTTP     *http.Client
	DB       *db.DB
	Volumes  *volumes.Service
	RunDir   string
	StateDir string
	Logger   *slog.Logger
	// BinaryPath and MarkerPath default to DefaultBinaryPath and DefaultMarkerPath.
	BinaryPath string
	MarkerPath string
	// ConnectOverride replaces `kopia repository connect s3` in tests using a disposable local repository.
	ConnectOverride func(ctx context.Context, s *session, st commands.Stream) error
}

// Service implements the kopia.* executors.
type Service struct {
	d     Deps
	binMu sync.Mutex
}

// New returns a Kopia Service with defaults filled in.
func New(d Deps) *Service {
	if d.Logger == nil {
		d.Logger = slog.Default()
	}
	if d.HTTP == nil {
		d.HTTP = &http.Client{Timeout: 30 * time.Minute}
	}
	if d.RunDir == "" {
		d.RunDir = "/run/forest"
	}
	if d.StateDir == "" {
		d.StateDir = "/var/lib/forest"
	}
	if d.BinaryPath == "" {
		d.BinaryPath = DefaultBinaryPath
	}
	if d.MarkerPath == "" {
		d.MarkerPath = DefaultMarkerPath
	}
	return &Service{d: d}
}

// Register adds all six kopia.* commands to the agent command registry.
func (s *Service) Register(reg *commands.Registry) {
	reg.Register("kopia.volume.backup", commands.Typed(s.VolumeBackup))
	reg.Register("kopia.volume.restore", commands.Typed(s.VolumeRestore))
	reg.Register("kopia.volume.drill", commands.Typed(s.VolumeDrill))
	reg.Register("kopia.db.backup", commands.Typed(s.DBBackup))
	reg.Register("kopia.db.restore", commands.Typed(s.DBRestore))
	reg.Register("kopia.db.drill", commands.Typed(s.DBDrill))
}

func payloadErr(format string, a ...any) error {
	return &commands.PayloadError{Err: fmt.Errorf(format, a...)}
}

func (s *Service) ensureBinary(ctx context.Context, spec BinarySpec, st commands.Stream) (string, error) {
	s.binMu.Lock()
	defer s.binMu.Unlock()

	markerFields := func(raw []byte) (ver, specSum, binSum string, ok bool) {
		f := strings.Fields(string(raw))
		if len(f) == 3 {
			return f[0], f[1], f[2], true
		}
		// Legacy 2-field markers from earlier dev builds (binary format only).
		if len(f) == 2 {
			return f[0], f[1], f[1], true
		}
		return "", "", "", false
	}
	realBin := s.d.FS.P(s.d.BinaryPath)
	cur, _ := s.d.FS.ReadFile(s.d.MarkerPath)
	if s.d.FS.Exists(s.d.BinaryPath) {
		if ver, specSum, binSum, ok := markerFields(cur); ok && ver == spec.Version && specSum == spec.SHA256 {
			if sum, err := system.FileSHA256(realBin); err == nil && sum == binSum {
				return realBin, nil
			}
		}
	}

	if err := os.MkdirAll(filepath.Dir(realBin), 0o755); err != nil {
		return "", err
	}
	if spec.Format == "binary" {
		fmt.Fprintf(st.Stdout(), "downloading kopia %s\n", spec.Version)
		if _, _, err := system.Download(ctx, s.d.HTTP, spec.URL, spec.SHA256, realBin, 0o755, nil); err != nil {
			return "", fmt.Errorf("download kopia: %w", err)
		}
		marker := []byte(spec.Version + " " + spec.SHA256 + " " + spec.SHA256 + "\n")
		if _, err := s.d.FS.WriteFile(s.d.MarkerPath, marker, 0o644); err != nil {
			return "", err
		}
		return realBin, nil
	}

	// tar.gz: download tarball, check its SHA-256 strictly, extract only the regular `kopia` binary.
	tmpDir, err := os.MkdirTemp(filepath.Dir(realBin), ".kopia-dl-*")
	if err != nil {
		return "", err
	}
	defer os.RemoveAll(tmpDir)
	archive := filepath.Join(tmpDir, "kopia.tar.gz")
	fmt.Fprintf(st.Stdout(), "downloading kopia %s archive\n", spec.Version)
	if _, _, err := system.Download(ctx, s.d.HTTP, spec.URL, spec.SHA256, archive, 0o600, nil); err != nil {
		return "", fmt.Errorf("download kopia: %w", err)
	}
	binTmp := filepath.Join(tmpDir, "kopia")
	if err := extractKopiaBinary(archive, binTmp); err != nil {
		return "", err
	}
	if err := os.Chmod(binTmp, 0o755); err != nil {
		return "", err
	}
	if err := os.Rename(binTmp, realBin); err != nil {
		return "", err
	}
	binSum, err := system.FileSHA256(realBin)
	if err != nil {
		return "", err
	}
	marker := []byte(spec.Version + " " + spec.SHA256 + " " + binSum + "\n")
	if _, err := s.d.FS.WriteFile(s.d.MarkerPath, marker, 0o644); err != nil {
		return "", err
	}
	return realBin, nil
}

func extractKopiaBinary(archivePath, destPath string) error {
	f, err := os.Open(archivePath)
	if err != nil {
		return err
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return fmt.Errorf("kopia archive gzip: %w", err)
	}
	defer gz.Close()
	tr := tar.NewReader(gz)
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return fmt.Errorf("kopia archive tar: %w", err)
		}
		if hdr.Typeflag != tar.TypeReg {
			continue
		}
		clean := path.Clean(hdr.Name)
		if path.Base(clean) != "kopia" || strings.HasPrefix(clean, "/") || strings.Contains(clean, "..") {
			continue
		}
		if hdr.Size <= 0 || hdr.Size > maxBinaryBytes {
			return fmt.Errorf("kopia binary entry has unexpected size %d", hdr.Size)
		}
		out, err := os.OpenFile(destPath, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o755)
		if err != nil {
			return err
		}
		n, copyErr := io.Copy(out, io.LimitReader(tr, maxBinaryBytes+1))
		closeErr := out.Close()
		if copyErr != nil {
			return copyErr
		}
		if closeErr != nil {
			return closeErr
		}
		if n > maxBinaryBytes {
			return errors.New("kopia binary exceeded size limit")
		}
		return nil
	}
	return errors.New("kopia binary not found in archive")
}

type session struct {
	svc        *Service
	bin        string
	dir        string
	configFile string
	cacheDir   string
	repo       RepoConfig
	env        []string
	secrets    []string
}

func (s *Service) openSession(ctx context.Context, repo RepoConfig, st commands.Stream) (*session, func(), error) {
	if err := repo.validate(); err != nil {
		return nil, nil, err
	}
	bin, err := s.ensureBinary(ctx, repo.Binary, st)
	if err != nil {
		return nil, nil, err
	}
	baseDir := s.d.FS.P(filepath.Join(s.d.RunDir, "kopia"))
	if err := os.MkdirAll(baseDir, 0o700); err != nil {
		return nil, nil, err
	}
	var rnd [12]byte
	if _, err := rand.Read(rnd[:]); err != nil {
		return nil, nil, err
	}
	sessDir := filepath.Join(baseDir, "sess-"+hex.EncodeToString(rnd[:]))
	if err := os.MkdirAll(filepath.Join(sessDir, "cache"), 0o700); err != nil {
		return nil, nil, err
	}
	cleanup := func() { _ = os.RemoveAll(sessDir) }

	sess := &session{
		svc:        s,
		bin:        bin,
		dir:        sessDir,
		configFile: filepath.Join(sessDir, "repository.config"),
		cacheDir:   filepath.Join(sessDir, "cache"),
		repo:       repo,
		env: []string{
			"AWS_ACCESS_KEY_ID=" + repo.AccessKeyID,
			"AWS_SECRET_ACCESS_KEY=" + repo.SecretAccessKey,
			"KOPIA_PASSWORD=" + repo.Password,
			"KOPIA_CHECK_FOR_UPDATES=false",
			"KOPIA_LOG_DIR=" + filepath.Join(sessDir, "logs"),
		},
		secrets: repo.Secrets(),
	}

	if s.d.ConnectOverride != nil {
		if err := s.d.ConnectOverride(ctx, sess, st); err != nil {
			cleanup()
			return nil, nil, err
		}
		return sess, cleanup, nil
	}

	args := []string{
		"repository", "connect", "s3",
		"--bucket", repo.Bucket,
		"--endpoint", repo.Endpoint,
		"--config-file", sess.configFile,
		"--cache-directory", sess.cacheDir,
		"--content-cache-size-mb", cacheSizeMB,
		"--metadata-cache-size-mb", cacheSizeMB,
		"--no-persist-credentials",
		"--no-check-for-updates",
		"--disable-file-logging",
		"--disable-content-log",
		"--override-hostname", repo.SourceHost,
		"--override-username", repo.user(),
	}
	if repo.Region != "" {
		args = append(args, "--region", repo.Region)
	}
	if prefix := normalizePrefix(repo.Prefix); prefix != "" {
		args = append(args, "--prefix", prefix)
	}
	if repo.DisableTLS {
		args = append(args, "--disable-tls")
	}
	var errBuf bytes.Buffer
	res, err := s.d.Runner.Run(ctx, runner.Cmd{
		Name:   bin,
		Args:   args,
		Env:    sess.env,
		Stdout: io.Discard,
		Stderr: &errBuf,
	})
	if err != nil {
		cleanup()
		return nil, nil, fmt.Errorf("kopia connect: %s", sess.mask(err.Error()))
	}
	if res.ExitCode != 0 {
		cleanup()
		return nil, nil, fmt.Errorf("kopia connect: exit %d: %s", res.ExitCode, sess.mask(lastLines(errBuf.String(), 5)))
	}
	return sess, cleanup, nil
}

func (sess *session) commonArgs() []string {
	return []string{
		"--config-file", sess.configFile,
		"--no-persist-credentials",
		"--disable-file-logging",
		"--disable-content-log",
	}
}

func (sess *session) run(ctx context.Context, stdin io.Reader, stdout io.Writer, stderr io.Writer, args ...string) (string, string, error) {
	argv := append(append([]string{}, args...), sess.commonArgs()...)
	var out, errBuf bytes.Buffer
	c := runner.Cmd{Name: sess.bin, Args: argv, Env: sess.env, Stdin: stdin, Stdout: &out, Stderr: &errBuf}
	if stdout != nil {
		c.Stdout = stdout
	}
	if stderr != nil {
		c.Stderr = io.MultiWriter(&errBuf, stderr)
	}
	res, err := sess.svc.d.Runner.Run(ctx, c)
	if err != nil {
		return out.String(), errBuf.String(), errors.New(sess.mask(err.Error()))
	}
	if res.ExitCode != 0 {
		return out.String(), errBuf.String(), fmt.Errorf("kopia %s: exit %d: %s", strings.Join(args[:min(2, len(args))], " "), res.ExitCode, sess.mask(lastLines(errBuf.String(), 5)))
	}
	return out.String(), errBuf.String(), nil
}

func (sess *session) mask(s string) string {
	for _, secret := range sess.secrets {
		if secret != "" {
			s = strings.ReplaceAll(s, secret, "***")
		}
	}
	return s
}

func normalizePrefix(p string) string {
	p = strings.Trim(strings.TrimSpace(p), "/")
	if p == "" {
		return ""
	}
	return p + "/"
}

func lastLines(s string, n int) string {
	var keep []string
	for _, l := range strings.Split(s, "\n") {
		if l = strings.TrimSpace(l); l != "" {
			keep = append(keep, l)
		}
	}
	if len(keep) > n {
		keep = keep[len(keep)-n:]
	}
	return strings.Join(keep, " | ")
}

func hashAndCount(r io.Reader) (string, int64, error) {
	h := sha256.New()
	n, err := io.Copy(h, r)
	if err != nil {
		return "", n, err
	}
	return hex.EncodeToString(h.Sum(nil)), n, nil
}
