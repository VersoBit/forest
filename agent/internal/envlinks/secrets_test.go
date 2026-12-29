package envlinks

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sync"
	"testing"
)

func TestSecretStoreSaveAvoidsFixedTempPath(t *testing.T) {
	path := filepath.Join(t.TempDir(), "run", "secrets.json")
	if err := os.MkdirAll(path+".tmp", 0o700); err != nil {
		t.Fatal(err)
	}
	store := SecretStore{Path: path}
	want := map[string]map[string]string{"job": {"PASSWORD": "secret"}}
	if err := store.Save(want); err != nil {
		t.Fatalf("Save with legacy .tmp directory present: %v", err)
	}
	if got := store.Load(); got["job"]["PASSWORD"] != "secret" {
		t.Fatalf("Load = %v, want %v", got, want)
	}
}

func TestSecretStoreConcurrentSaveIsAtomic(t *testing.T) {
	path := filepath.Join(t.TempDir(), "run", "secrets.json")
	store := SecretStore{Path: path}
	const workers = 16
	var wg sync.WaitGroup
	errs := make(chan error, workers)
	for i := 0; i < workers; i++ {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			if err := store.Save(map[string]map[string]string{
				fmt.Sprintf("job-%d", i): {"PASSWORD": fmt.Sprintf("secret-%d", i)},
			}); err != nil {
				errs <- err
			}
		}(i)
	}
	wg.Wait()
	close(errs)
	for err := range errs {
		t.Error(err)
	}
	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	var got map[string]map[string]string
	if err := json.Unmarshal(b, &got); err != nil {
		t.Fatalf("secrets file corrupt (%v): %s", err, b)
	}
	if len(got) != 1 {
		t.Fatalf("stored secrets = %v, want one complete entry", got)
	}
	for name, env := range got {
		if name == "" || env["PASSWORD"] == "" {
			t.Fatalf("incomplete entry: %v", got)
		}
	}
	ents, err := os.ReadDir(filepath.Dir(path))
	if err != nil {
		t.Fatal(err)
	}
	if len(ents) != 1 || ents[0].Name() != "secrets.json" {
		t.Fatalf("temporary files left behind: %v", ents)
	}
}
