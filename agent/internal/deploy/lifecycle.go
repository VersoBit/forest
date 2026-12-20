package deploy

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/VersoBit/forest/agent/internal/commands"
	"github.com/VersoBit/forest/agent/internal/redact"
	"github.com/VersoBit/forest/agent/internal/runner"
)

// SharedPath is a path linked from the release into shared/.
type SharedPath struct {
	Path string `json:"path"`
	Type string `json:"type,omitempty"` // dir (default) | file
}

// EnvFile is the site's dotenv: written to the tmpfs (Options.EnvDir), with shared/<path> a symlink to it.
type EnvFile struct {
	Content string `json:"content"`
	Path    string `json:"path,omitempty"`
}

// PreparePayload is deploy.prepare.
type PreparePayload struct {
	Site         string        `json:"site"`
	ReleaseID    string        `json:"release_id"`
	SitesRoot    string        `json:"sites_root,omitempty"`
	SharedPaths  *[]SharedPath `json:"shared_paths,omitempty"`
	EnvFile      *EnvFile      `json:"env_file,omitempty"`
	Owner        *Owner        `json:"owner,omitempty"`
	WritableDirs []string      `json:"writable_dirs,omitempty"`
	Context      *Context      `json:"context,omitempty"`
	Mask         []string      `json:"mask,omitempty"`
	// ConfigCache gives the release a tmpfs cache directory linked as .forest-cache (Laravel's config cache).
	ConfigCache bool `json:"config_cache,omitempty"`
}

// Secrets are the values of the masked variables in the env file.
func (p PreparePayload) Secrets() []string {
	if p.EnvFile == nil {
		return nil
	}
	return redact.FromDotenv(p.EnvFile.Content, p.Mask)
}

// PrepareResult is deploy.prepare's result.
type PrepareResult struct {
	Changed bool     `json:"changed"`
	Links   []string `json:"links"`
}

// DefaultShared matches the schema default.
var DefaultShared = []SharedPath{{Path: "storage", Type: "dir"}, {Path: ".env", Type: "file"}}

// Prepare creates shared paths, seeds them from the first release that ships them, and replaces the
// release copies with relative symlinks into shared/.
func (d *Deployer) Prepare(ctx context.Context, p PreparePayload, s commands.Stream) (_ any, err error) {
	defer d.failed(lifecycle{site: p.Site, phase: PhasePrepare, releaseID: p.ReleaseID, ctx: p.Context, mask: redact.FromContext(ctx)}, &err)
	st, err := d.site(p.Site, p.SitesRoot)
	if err != nil {
		return nil, err
	}
	if err := checkRelease(p.ReleaseID); err != nil {
		return nil, err
	}
	rel := st.release(p.ReleaseID)
	if _, err := os.Stat(rel); err != nil {
		return nil, fmt.Errorf("release %s not fetched", p.ReleaseID)
	}
	shared := DefaultShared
	if p.SharedPaths != nil {
		shared = *p.SharedPaths
	}
	// The site user owns the site directory: a shared/ it replaced with a symlink is never followed (chown, chmod and
	// the env link below would act on the link's target).
	if fi, err := os.Lstat(st.shared()); err == nil && fi.Mode()&fs.ModeSymlink != 0 {
		return nil, fmt.Errorf("%s is a symlink: refusing to prepare through it", st.shared())
	}
	if err := os.MkdirAll(st.shared(), 0o755); err != nil {
		return nil, err
	}
	res := PrepareResult{Links: []string{}}
	chownHost := func(real string) error {
		if p.Owner == nil || p.Owner.User == "" || !d.o.FS.IsReal() {
			return nil
		}
		return d.o.FS.Chown(real, p.Owner.User, p.Owner.Group)
	}
	// shared/ holds .env and storage (logs, sessions, uploads): owned by the site user and closed to other local
	// users like the releases (the site group and the edge user keep access).
	if err := chownHost(filepath.Join(st.host, "shared")); err != nil {
		return nil, err
	}
	if _, err := closeDir(st.shared()); err != nil {
		return nil, err
	}
	if p.EnvFile != nil {
		envPath := p.EnvFile.Path
		if envPath == "" {
			envPath = ".env"
		}
		c, err := cleanRel(envPath)
		if err != nil {
			return nil, err
		}
		// Env files hold secrets: on the tmpfs only, 0440, never world-readable.
		ch, err := d.writeEnv(st, p.Site, c, p.EnvFile.Content, p.Owner)
		if err != nil {
			return nil, err
		}
		res.Changed = res.Changed || ch
	}
	if p.ConfigCache {
		if err := d.releaseCache(st, p.Site, p.ReleaseID, p.Owner); err != nil {
			return nil, err
		}
	}
	for _, sp := range shared {
		c, err := cleanRel(sp.Path)
		if err != nil {
			return nil, err
		}
		sharedTarget := filepath.Join(st.shared(), c)
		inRelease := filepath.Join(rel, c)
		if err := noSymlinkParents(rel, filepath.Dir(inRelease)); err != nil {
			return nil, fmt.Errorf("shared path %s: %w", c, err)
		}
		// Seed shared/ from the release on first deploy (e.g. storage/ skeleton).
		if _, err := os.Lstat(sharedTarget); errors.Is(err, fs.ErrNotExist) {
			if err := os.MkdirAll(filepath.Dir(sharedTarget), 0o755); err != nil {
				return nil, err
			}
			if li, err := os.Lstat(inRelease); err == nil && li.Mode()&os.ModeSymlink == 0 {
				if err := os.Rename(inRelease, sharedTarget); err != nil {
					return nil, err
				}
			} else if sp.Type == "file" {
				if err := os.WriteFile(sharedTarget, nil, 0o640); err != nil {
					return nil, err
				}
			} else if err := os.MkdirAll(sharedTarget, 0o775); err != nil {
				return nil, err
			}
			if err := chownHost(sharedTarget); err != nil {
				return nil, err
			}
			res.Changed = true
		}
		want, err := relLink(inRelease, sharedTarget)
		if err != nil {
			return nil, err
		}
		if cur, err := os.Readlink(inRelease); err == nil && cur == want {
			res.Links = append(res.Links, c)
			continue
		}
		if err := os.RemoveAll(inRelease); err != nil {
			return nil, err
		}
		if err := os.MkdirAll(filepath.Dir(inRelease), 0o755); err != nil {
			return nil, err
		}
		if err := os.Symlink(want, inRelease); err != nil {
			return nil, err
		}
		if p.Owner != nil && p.Owner.User != "" && d.o.FS.IsReal() {
			_ = d.o.FS.Chown(inRelease, p.Owner.User, p.Owner.Group)
		}
		res.Links = append(res.Links, c)
		res.Changed = true
		fmt.Fprintf(s.Stdout(), "linked %s -> %s\n", c, want)
	}
	for _, w := range p.WritableDirs {
		c, err := cleanRel(w)
		if err != nil {
			return nil, err
		}
		dir := filepath.Join(rel, c)
		if err := os.MkdirAll(dir, 0o775); err != nil {
			return nil, err
		}
		ch, err := groupWritable(st.real, dir)
		if err != nil {
			return nil, fmt.Errorf("writable dir %s: %w", c, err)
		}
		res.Changed = res.Changed || ch
		if err := chownHost(dir); err != nil {
			return nil, err
		}
	}
	return res, nil
}

// Context of a deployment exposed as FOREST_* variables.
type Context struct {
	SiteID       string `json:"site_id,omitempty"`
	DeploymentID string `json:"deployment_id,omitempty"`
	Commit       string `json:"commit,omitempty"`
	Author       string `json:"author,omitempty"`
	Branch       string `json:"branch,omitempty"`
	Trigger      string `json:"trigger,omitempty"`
	PHPBinary    string `json:"php_binary,omitempty"`
}

// HookPayload is deploy.hook.
type HookPayload struct {
	Site      string            `json:"site"`
	ReleaseID string            `json:"release_id"`
	SitesRoot string            `json:"sites_root,omitempty"`
	Name      string            `json:"name"`
	Script    string            `json:"script"`
	Shell     string            `json:"shell,omitempty"`
	User      string            `json:"user,omitempty"`
	Cwd       string            `json:"cwd,omitempty"`
	Env       map[string]string `json:"env,omitempty"`
	Context   *Context          `json:"context,omitempty"`
	// Mask names the secret variables of env and of the site's env file (which the script may print).
	Mask []string `json:"mask,omitempty"`
}

// Secrets are the values of the masked variables in env.
func (p HookPayload) Secrets() []string { return redact.FromEnv(p.Env, p.Mask) }

// HookResult is deploy.hook's result.
type HookResult struct {
	ExitCode   int   `json:"exit_code"`
	DurationMS int64 `json:"duration_ms"`
}

// HookEnv builds the FOREST_* environment for a hook.
func HookEnv(site, siteRoot, releaseDir, releaseID string, c *Context, extra map[string]string) []string {
	if c == nil {
		c = &Context{}
	}
	php := c.PHPBinary
	if php == "" {
		php = "php"
	}
	env := []string{
		"FOREST_SITE=" + site,
		"FOREST_SITE_ROOT=" + siteRoot,
		"FOREST_SHARED_DIR=" + filepath.Join(siteRoot, "shared"),
		"FOREST_RELEASE_DIR=" + releaseDir,
		"FOREST_RELEASE_ID=" + releaseID,
		"FOREST_CURRENT_DIR=" + filepath.Join(siteRoot, "current"),
		"FOREST_SITE_ID=" + c.SiteID,
		"FOREST_DEPLOYMENT_ID=" + c.DeploymentID,
		"FOREST_COMMIT=" + c.Commit,
		"FOREST_AUTHOR=" + c.Author,
		"FOREST_BRANCH=" + c.Branch,
		"FOREST_TRIGGER=" + c.Trigger,
		"FOREST_PHP_BINARY=" + php,
		// Macros are split out by the control plane into separate commands; inside a hook they are no-ops.
		"FOREST_FETCH=:", "FOREST_ACTIVATE=:", "FOREST_RESTART_PROCS=:",
	}
	keys := make([]string, 0, len(extra))
	for k := range extra {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		env = append(env, k+"="+extra[k])
	}
	return env
}

// Hook runs one deploy script step. A non-zero exit fails the command with that exit code.
func (d *Deployer) Hook(ctx context.Context, p HookPayload, s commands.Stream) (_ any, err error) {
	defer d.failed(lifecycle{site: p.Site, phase: PhaseHook, releaseID: p.ReleaseID, hook: p.Name, ctx: p.Context, mask: redact.FromContext(ctx)}, &err)
	st, err := d.site(p.Site, p.SitesRoot)
	if err != nil {
		return nil, err
	}
	// Scripts read the site's .env (php artisan, node): its secrets are masked too.
	redact.Add(ctx, d.envSecrets(p.Site, p.Mask)...)
	if err := checkRelease(p.ReleaseID); err != nil {
		return nil, err
	}
	shell := p.Shell
	if shell == "" {
		shell = "/bin/bash"
	}
	releaseHost := st.hostRelease(p.ReleaseID)
	var cwd string
	switch p.Cwd {
	case "", "release":
		cwd = st.release(p.ReleaseID)
	case "current":
		cwd = st.current()
	case "site_root":
		cwd = st.real
	default:
		return nil, &commands.PayloadError{Err: fmt.Errorf("invalid cwd %q", p.Cwd)}
	}
	if _, err := os.Stat(cwd); err != nil {
		return nil, fmt.Errorf("hook cwd: %w", err)
	}
	args := []string{"-c", p.Script}
	if strings.HasSuffix(shell, "bash") {
		args = []string{"-eo", "pipefail", "-c", p.Script}
	}
	env := HookEnv(p.Site, st.host, releaseHost, p.ReleaseID, p.Context, p.Env)
	env = append(env, "FOREST_HOOK="+p.Name)
	start := time.Now()
	fmt.Fprintf(s.Stdout(), "$ [%s] running as %s in %s\n", p.Name, orDefault(p.User, "agent user"), p.Cwd)
	r, err := d.o.Runner.Run(ctx, runner.Cmd{Name: shell, Args: args, Dir: cwd, Env: env, User: p.User, Stdout: s.Stdout(), Stderr: s.Stderr()})
	res := HookResult{ExitCode: r.ExitCode, DurationMS: time.Since(start).Milliseconds()}
	if err != nil {
		return res, err
	}
	if r.ExitCode != 0 {
		return res, &commands.ExitError{Code: r.ExitCode, Err: fmt.Errorf("hook %s exited with status %d", p.Name, r.ExitCode)}
	}
	return res, nil
}

func orDefault(s, d string) string {
	if s == "" {
		return d
	}
	return s
}

// Reload is an action after a swap.
type Reload struct {
	Kind string `json:"kind"`
	Name string `json:"name,omitempty"`
}

// ActivatePayload is deploy.activate.
type ActivatePayload struct {
	Site      string   `json:"site"`
	ReleaseID string   `json:"release_id"`
	SitesRoot string   `json:"sites_root,omitempty"`
	Reload    []Reload `json:"reload,omitempty"`
	Context   *Context `json:"context,omitempty"`
}

// ActivateResult is deploy.activate's result.
type ActivateResult struct {
	Changed           bool   `json:"changed"`
	PreviousReleaseID string `json:"previous_release_id,omitempty"`
	ReleaseID         string `json:"release_id"`
}

// Activate atomically swaps `current` and runs reloads when it changed.
func (d *Deployer) Activate(ctx context.Context, p ActivatePayload, s commands.Stream) (_ any, err error) {
	lc := lifecycle{site: p.Site, phase: PhaseActivate, releaseID: p.ReleaseID, ctx: p.Context}
	defer d.failed(lc, &err)
	st, err := d.site(p.Site, p.SitesRoot)
	if err != nil {
		return nil, err
	}
	if err := checkRelease(p.ReleaseID); err != nil {
		return nil, err
	}
	unlock := d.lock(p.Site)
	defer unlock()
	prev, err := currentRelease(st)
	if err != nil {
		return nil, err
	}
	res := ActivateResult{PreviousReleaseID: prev, ReleaseID: p.ReleaseID}
	if prev == p.ReleaseID {
		fmt.Fprintf(s.Stdout(), "release %s already active\n", p.ReleaseID)
		return res, nil
	}
	if err := swapCurrent(st, p.ReleaseID); err != nil {
		return nil, err
	}
	res.Changed = true
	fmt.Fprintf(s.Stdout(), "current -> releases/%s (was %s)\n", p.ReleaseID, orDefault(prev, "none"))
	if err := d.reload(ctx, p.Reload, s); err != nil {
		return res, err
	}
	d.emit(lc, StatusSucceeded, nil)
	return res, nil
}

// RollbackPayload is deploy.rollback.
type RollbackPayload struct {
	Site      string   `json:"site"`
	SitesRoot string   `json:"sites_root,omitempty"`
	ReleaseID string   `json:"release_id,omitempty"`
	Reload    []Reload `json:"reload,omitempty"`
	Context   *Context `json:"context,omitempty"`
}

// RollbackResult is deploy.rollback's result.
type RollbackResult struct {
	Changed       bool   `json:"changed"`
	FromReleaseID string `json:"from_release_id,omitempty"`
	ToReleaseID   string `json:"to_release_id"`
}

// Rollback points current at the given release, or the newest release older than current.
func (d *Deployer) Rollback(ctx context.Context, p RollbackPayload, s commands.Stream) (_ any, err error) {
	lc := lifecycle{site: p.Site, phase: PhaseRollback, releaseID: p.ReleaseID, ctx: p.Context}
	defer d.failed(lc, &err)
	st, err := d.site(p.Site, p.SitesRoot)
	if err != nil {
		return nil, err
	}
	unlock := d.lock(p.Site)
	defer unlock()
	cur, err := currentRelease(st)
	if err != nil {
		return nil, err
	}
	target := p.ReleaseID
	if target == "" {
		ids, err := listReleases(st)
		if err != nil {
			return nil, err
		}
		for i := len(ids) - 1; i >= 0; i-- {
			if cur == "" || ids[i] < cur {
				target = ids[i]
				break
			}
		}
		if target == "" {
			return nil, errors.New("no earlier release to roll back to")
		}
	} else if err := checkRelease(target); err != nil {
		return nil, err
	}
	res := RollbackResult{FromReleaseID: cur, ToReleaseID: target}
	if cur == target {
		return res, nil
	}
	if err := swapCurrent(st, target); err != nil {
		return nil, err
	}
	res.Changed = true
	fmt.Fprintf(s.Stdout(), "rolled back current: %s -> %s\n", orDefault(cur, "none"), target)
	lc.releaseID = target
	if err := d.reload(ctx, p.Reload, s); err != nil {
		return res, err
	}
	d.emit(lc, StatusRolledBack, nil)
	return res, nil
}

// PrunePayload is deploy.prune.
type PrunePayload struct {
	Site      string   `json:"site"`
	SitesRoot string   `json:"sites_root,omitempty"`
	Keep      int      `json:"keep,omitempty"`
	Protect   []string `json:"protect,omitempty"`
}

// PruneResult is deploy.prune's result.
type PruneResult struct {
	Changed bool     `json:"changed"`
	Removed []string `json:"removed"`
	Kept    []string `json:"kept"`
}

// Prune keeps the newest `keep` releases plus current and protected ones.
func (d *Deployer) Prune(ctx context.Context, p PrunePayload, s commands.Stream) (any, error) {
	st, err := d.site(p.Site, p.SitesRoot)
	if err != nil {
		return nil, err
	}
	keep := p.Keep
	if keep <= 0 {
		keep = 5
	}
	unlock := d.lock(p.Site)
	defer unlock()
	cur, err := currentRelease(st)
	if err != nil {
		return nil, err
	}
	ids, err := listReleases(st)
	if err != nil {
		return nil, err
	}
	protected := map[string]bool{cur: true}
	for _, id := range p.Protect {
		protected[id] = true
	}
	res := PruneResult{Removed: []string{}, Kept: []string{}}
	for i := len(ids) - 1; i >= 0; i-- {
		id := ids[i]
		if protected[id] || len(ids)-i <= keep {
			res.Kept = append(res.Kept, id)
			continue
		}
		if err := os.RemoveAll(st.release(id)); err != nil {
			return res, err
		}
		_ = os.RemoveAll(d.o.FS.P(CacheDir(d.o.EnvDir, p.Site, id)))
		res.Removed = append(res.Removed, id)
		fmt.Fprintf(s.Stdout(), "removed release %s\n", id)
	}
	// Leftovers of interrupted fetches.
	if ents, err := os.ReadDir(st.releases()); err == nil {
		for _, e := range ents {
			if strings.HasPrefix(e.Name(), ".") && strings.Contains(e.Name(), ".partial-") {
				if info, err := e.Info(); err == nil && time.Since(info.ModTime()) > time.Hour {
					_ = os.RemoveAll(filepath.Join(st.releases(), e.Name()))
				}
			}
		}
	}
	res.Changed = len(res.Removed) > 0
	return res, nil
}

var phpVersionRE = strings.NewReplacer(".", "")

func (d *Deployer) reload(ctx context.Context, rs []Reload, s commands.Stream) error {
	var errs []error
	for _, r := range rs {
		var err error
		switch r.Kind {
		case "php_fpm":
			if _, perr := strconv.ParseFloat(r.Name, 64); perr != nil || phpVersionRE.Replace(r.Name) == "" {
				err = fmt.Errorf("php_fpm reload needs a version name, got %q", r.Name)
				break
			}
			_, err = runner.Check(ctx, d.o.Runner, runner.Cmd{Name: "systemctl", Args: []string{"reload", "php" + r.Name + "-fpm"}, Stderr: s.Stderr()})
		case "systemd":
			_, err = runner.Check(ctx, d.o.Runner, runner.Cmd{Name: "systemctl", Args: []string{"reload-or-restart", r.Name}, Stderr: s.Stderr()})
		case "proc":
			if d.o.Procs == nil {
				err = errors.New("process supervisor unavailable")
				break
			}
			var names []string
			if r.Name != "" {
				names = []string{r.Name}
			}
			err = d.o.Procs.Restart(ctx, names)
		case "site_procs":
			// A site's programs (they read its .env when they start).
			if d.o.Procs == nil {
				err = errors.New("process supervisor unavailable")
				break
			}
			if !slugRE.MatchString(r.Name) {
				err = fmt.Errorf("site_procs reload needs a site slug, got %q", r.Name)
				break
			}
			_, err = d.o.Procs.RestartSite(ctx, r.Name)
		case "frankenphp":
			if d.o.Workers == nil {
				err = errors.New("edge client unavailable")
				break
			}
			err = d.o.Workers.ReloadFrankenPHP(ctx)
		default:
			err = fmt.Errorf("unknown reload kind %q", r.Kind)
		}
		if err != nil {
			errs = append(errs, fmt.Errorf("reload %s %s: %w", r.Kind, r.Name, err))
		} else {
			fmt.Fprintf(s.Stdout(), "reloaded %s %s\n", r.Kind, r.Name)
		}
	}
	return errors.Join(errs...)
}

// groupWritable makes a writable dir (often a symlink into shared/, e.g. storage) group-writable all
// the way down: dirs 2775 (setgid keeps the site group on new files) with a default ACL that gives new
// files group write regardless of the creating process's umask, files g+w. The web server joins
// the site group, so under FrankenPHP (which runs PHP as the edge user) Laravel can write logs, cache
// and sessions. The target must stay inside the site root, and symlinks inside it are never followed.
func groupWritable(siteRoot, dir string) (bool, error) {
	real, err := filepath.EvalSymlinks(dir)
	if err != nil {
		return false, err
	}
	root, err := filepath.EvalSymlinks(siteRoot)
	if err != nil {
		return false, err
	}
	if real != root && !strings.HasPrefix(real, root+string(filepath.Separator)) {
		return false, fmt.Errorf("%s resolves outside the site (%s)", dir, real)
	}
	changed := false
	err = filepath.WalkDir(real, func(p string, e fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if e.Type()&fs.ModeSymlink != 0 {
			return nil
		}
		info, err := e.Info()
		if err != nil {
			return err
		}
		want := info.Mode().Perm() | 0o020
		if e.IsDir() {
			want = 0o775 | fs.ModeSetgid
			// New files get group write whoever creates them (see groupSharedDefaultACL).
			ch, err := setGroupSharedACL(p)
			if err != nil {
				return fmt.Errorf("default ACL on %s: %w", p, err)
			}
			changed = changed || ch
		}
		if info.Mode()&(fs.ModePerm|fs.ModeSetgid) == want {
			return nil
		}
		changed = true
		return os.Chmod(p, want)
	})
	return changed, err
}
