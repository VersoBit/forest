package builder

import (
	"bytes"
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

// fakeGitSetup materializes setup(dir) as the checkout on `git init` and answers `git log`.
func fakeGitSetup(t *testing.T, f *runnertest.Fake, setup func(dir string) error) {
	t.Helper()
	f.OnFunc("git -C ", func(c runnertest.Call) (runner.Result, error) {
		dir, sub := c.Args[1], c.Args[2]
		switch sub {
		case "init":
			if err := os.MkdirAll(filepath.Join(dir, ".git"), 0o755); err != nil {
				return runner.Result{}, err
			}
			if err := os.WriteFile(filepath.Join(dir, ".git", "HEAD"), []byte("ref: refs/heads/main\n"), 0o644); err != nil {
				return runner.Result{}, err
			}
			if err := setup(dir); err != nil {
				return runner.Result{}, err
			}
		case "log":
			return runner.Result{Stdout: []byte("0123456789abcdef0123456789abcdef01234567 1700000000\n")}, nil
		}
		return runner.Result{}, nil
	})
}

func dockerSpecJob(id, context, dockerfile string) Job {
	return Job{ID: id, Mode: ModeDocker, Repo: Repo{URL: "https://github.com/acme/app.git"}, Docker: &DockerSpec{
		Image: "r.test/app:1", Context: context, Dockerfile: dockerfile,
	}}
}

func runDockerBuild(t *testing.T, f *runnertest.Fake, job Job) (string, error) {
	t.Helper()
	b := newBuilder(t, f)
	var out bytes.Buffer
	if _, err := b.Build(context.Background(), job, NewNDJSONSink(&out)); err != nil {
		return "", err
	}
	line := ""
	for _, c := range f.Calls() {
		if strings.HasPrefix(c.Line, "docker buildx build") {
			line = c.Line
		}
	}
	return line, nil
}

func TestDockerBuildRefusesPathsOutsideTheCheckout(t *testing.T) {
	outside := t.TempDir()
	if err := os.WriteFile(filepath.Join(outside, "Dockerfile"), []byte("FROM scratch\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	writeDockerfile := func(dir string) error {
		if err := os.MkdirAll(filepath.Join(dir, "web"), 0o755); err != nil {
			return err
		}
		return os.WriteFile(filepath.Join(dir, "Dockerfile"), []byte("FROM scratch\n"), 0o644)
	}

	for _, tc := range []struct {
		name       string
		context    string
		dockerfile string
		setup      func(dir string) error
	}{
		{
			name:    "context traversal",
			context: "../escape",
		},
		{
			name:    "context absolute path",
			context: "/etc",
		},
		{
			name:    "context symlink escape",
			context: "link",
			setup: func(dir string) error {
				return os.Symlink(outside, filepath.Join(dir, "link"))
			},
		},
		{
			name:       "dockerfile traversal",
			dockerfile: "../Dockerfile",
			setup:      writeDockerfile,
		},
		{
			name:       "dockerfile absolute path",
			dockerfile: "/Dockerfile",
			setup:      writeDockerfile,
		},
		{
			name:       "dockerfile symlink escape",
			dockerfile: "Dockerfile",
			setup: func(dir string) error {
				return os.Symlink(filepath.Join(outside, "Dockerfile"), filepath.Join(dir, "Dockerfile"))
			},
		},
		{
			name:       "dockerfile dangling symlink escape",
			dockerfile: "Dockerfile",
			setup: func(dir string) error {
				return os.Symlink(filepath.Join(outside, "missing"), filepath.Join(dir, "Dockerfile"))
			},
		},
		{
			name: "default dockerfile symlink escape",
			setup: func(dir string) error {
				return os.Symlink(filepath.Join(outside, "Dockerfile"), filepath.Join(dir, "Dockerfile"))
			},
		},
		{
			name: "default dockerfile dangling symlink escape",
			setup: func(dir string) error {
				return os.Symlink(filepath.Join(outside, "missing"), filepath.Join(dir, "Dockerfile"))
			},
		},
	} {
		tc := tc
		t.Run(tc.name, func(t *testing.T) {
			f := &runnertest.Fake{}
			fakeGitSetup(t, f, func(dir string) error {
				if tc.setup != nil {
					return tc.setup(dir)
				}
				return nil
			})
			line, err := runDockerBuild(t, f, dockerSpecJob("b-escape", tc.context, tc.dockerfile))
			if err == nil {
				t.Fatalf("build accepted (line %q)", line)
			}
			if f.Ran("docker buildx build") {
				t.Fatalf("docker build ran despite refusal: %v", f.Lines())
			}
		})
	}
}

func TestDockerBuildAllowsPathsInsideTheCheckout(t *testing.T) {
	for _, tc := range []struct {
		name       string
		context    string
		dockerfile string
		setup      func(dir string) error
		wantFile   string
		wantCtx    string
	}{
		{
			name:       "relative context and dockerfile",
			context:    "web",
			dockerfile: "web/Dockerfile.prod",
			setup: func(dir string) error {
				if err := os.MkdirAll(filepath.Join(dir, "web"), 0o755); err != nil {
					return err
				}
				return os.WriteFile(filepath.Join(dir, "web", "Dockerfile.prod"), []byte("FROM scratch\n"), 0o644)
			},
			wantFile: filepath.Join("src", "web", "Dockerfile.prod"),
			wantCtx:  filepath.Join("src", "web"),
		},
		{
			name:       "dockerfile symlink inside the checkout",
			context:    "web",
			dockerfile: "web/Dockerfile",
			setup: func(dir string) error {
				if err := os.MkdirAll(filepath.Join(dir, "web"), 0o755); err != nil {
					return err
				}
				if err := os.MkdirAll(filepath.Join(dir, "shared"), 0o755); err != nil {
					return err
				}
				if err := os.WriteFile(filepath.Join(dir, "shared", "Dockerfile"), []byte("FROM scratch\n"), 0o644); err != nil {
					return err
				}
				return os.Symlink(filepath.Join("..", "shared", "Dockerfile"), filepath.Join(dir, "web", "Dockerfile"))
			},
			wantFile: filepath.Join("src", "web", "Dockerfile"),
			wantCtx:  filepath.Join("src", "web"),
		},
		{
			name: "default dockerfile symlink inside the checkout",
			setup: func(dir string) error {
				if err := os.MkdirAll(filepath.Join(dir, "shared"), 0o755); err != nil {
					return err
				}
				if err := os.WriteFile(filepath.Join(dir, "shared", "Dockerfile"), []byte("FROM scratch\n"), 0o644); err != nil {
					return err
				}
				return os.Symlink(filepath.Join("shared", "Dockerfile"), filepath.Join(dir, "Dockerfile"))
			},
			wantFile: filepath.Join("src", "Dockerfile"),
			wantCtx:  filepath.Join("src"),
		},
	} {
		tc := tc
		t.Run(tc.name, func(t *testing.T) {
			f := &runnertest.Fake{}
			fakeGitSetup(t, f, tc.setup)
			f.OnFunc("docker buildx build", writeMetadata)
			line, err := runDockerBuild(t, f, dockerSpecJob("b-valid", tc.context, tc.dockerfile))
			if err != nil {
				t.Fatal(err)
			}
			for _, want := range []string{
				tc.wantFile + " ",
				"--builder forest",
			} {
				if !strings.Contains(line, want) {
					t.Errorf("missing %q in %s", want, line)
				}
			}
			if !strings.HasSuffix(line, tc.wantCtx) {
				t.Errorf("context should end in %s: %s", tc.wantCtx, line)
			}
		})
	}
}
