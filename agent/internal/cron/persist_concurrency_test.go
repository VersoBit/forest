package cron

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func TestConcurrentApplyPersistsFinalStateConsistently(t *testing.T) {
	dir := t.TempDir()
	stateDir := filepath.Join(dir, "state")
	secretsPath := filepath.Join(dir, "run", "cron-secrets.json")
	s := New(Options{StateDir: stateDir, SecretsPath: secretsPath, Runner: &runnertest.Fake{},
		Clock: &fakeClock{now: time.Date(2026, 1, 1, 0, 0, 0, 0, time.UTC)}})

	const workers, iters = 8, 12
	var wg sync.WaitGroup
	errs := make(chan error, workers)
	for g := 0; g < workers; g++ {
		wg.Add(1)
		go func(g int) {
			defer wg.Done()
			for i := 0; i < iters; i++ {
				name := fmt.Sprintf("job-%d-%d", g, i)
				if _, err := s.Apply([]Job{
					{Name: name, Schedule: "* * * * *", Command: "true",
						Env: map[string]string{"APP_ENV": "prod", "DB_PASSWORD": fmt.Sprintf("secret-%d-%d", g, i)}, Mask: []string{"DB_PASSWORD"}},
					{Name: name + "-b", Schedule: "*/5 * * * *", Command: "true"},
				}); err != nil {
					errs <- fmt.Errorf("goroutine %d iter %d: %w", g, i, err)
					return
				}
			}
		}(g)
	}
	wg.Wait()
	close(errs)
	for err := range errs {
		t.Error(err)
	}

	s.mu.Lock()
	memJobs := map[string]Job{}
	for name, e := range s.entries {
		memJobs[name] = e.job
	}
	s.mu.Unlock()
	if len(memJobs) != 2 {
		t.Fatalf("in-memory jobs = %v, want final set of 2", memJobs)
	}

	b, err := os.ReadFile(filepath.Join(stateDir, "cron.json"))
	if err != nil {
		t.Fatal(err)
	}
	var st stateFile
	if err := json.Unmarshal(b, &st); err != nil {
		t.Fatalf("cron.json corrupt (%v): %s", err, b)
	}
	if len(st.Jobs) != 2 {
		t.Fatalf("disk jobs = %d, want 2: %+v", len(st.Jobs), st.Jobs)
	}
	for _, j := range st.Jobs {
		if _, ok := memJobs[j.Name]; !ok {
			t.Fatalf("stale disk job %q; memory has %v", j.Name, memJobs)
		}
	}
	if strings.Contains(string(b), "secret-") {
		t.Fatalf("secret leaked into cron.json: %s", b)
	}

	sb, err := os.ReadFile(secretsPath)
	if err != nil {
		t.Fatal(err)
	}
	var stored map[string]map[string]string
	if err := json.Unmarshal(sb, &stored); err != nil {
		t.Fatalf("cron-secrets.json corrupt (%v): %s", err, sb)
	}
	for name, j := range memJobs {
		if want := j.Env["DB_PASSWORD"]; want != "" && stored[name]["DB_PASSWORD"] != want {
			t.Fatalf("stored secret for %s = %q, want %q", name, stored[name]["DB_PASSWORD"], want)
		}
	}

	for _, d := range []string{stateDir, filepath.Dir(secretsPath)} {
		ents, err := os.ReadDir(d)
		if err != nil {
			t.Fatal(err)
		}
		for _, e := range ents {
			if e.Name() != "cron.json" && e.Name() != "cron-secrets.json" {
				t.Fatalf("temporary file left in %s: %s", d, e.Name())
			}
		}
	}
}

func TestPersistDoesNotUseFixedTempPaths(t *testing.T) {
	dir := t.TempDir()
	stateDir := filepath.Join(dir, "state")
	secretsPath := filepath.Join(dir, "run", "cron-secrets.json")
	// The old fixed `.tmp` paths being directories must not break persistence anymore.
	if err := os.MkdirAll(filepath.Join(stateDir, "cron.json.tmp"), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(secretsPath+".tmp", 0o700); err != nil {
		t.Fatal(err)
	}
	s := New(Options{StateDir: stateDir, SecretsPath: secretsPath, Runner: &runnertest.Fake{},
		Clock: &fakeClock{now: time.Date(2026, 1, 1, 0, 0, 0, 0, time.UTC)}})
	if _, err := s.Apply([]Job{{Name: "shop.backup", Schedule: "0 * * * *", Command: "true", Site: "shop",
		Env: map[string]string{"DB_PASSWORD": "pw-123456"}, Mask: []string{"DB_PASSWORD"}}}); err != nil {
		t.Fatalf("Apply failed with legacy .tmp directory present: %v", err)
	}
	var st stateFile
	b, err := os.ReadFile(filepath.Join(stateDir, "cron.json"))
	if err != nil || json.Unmarshal(b, &st) != nil || len(st.Jobs) != 1 || st.Jobs[0].Name != "shop.backup" {
		t.Fatalf("cron.json = %s, err %v", b, err)
	}
	store := map[string]map[string]string{}
	sb, err := os.ReadFile(secretsPath)
	if err != nil || json.Unmarshal(sb, &store) != nil || store["shop.backup"]["DB_PASSWORD"] != "pw-123456" {
		t.Fatalf("secrets = %s, err %v", sb, err)
	}
}
