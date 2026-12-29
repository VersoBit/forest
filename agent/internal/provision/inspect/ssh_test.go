package inspect

import (
	"context"
	"os"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/runner"
	"github.com/VersoBit/forest/agent/internal/runner/runnertest"
)

func TestInspectAuthorizedKeysFilesDisablesOnNone(t *testing.T) {
	defaults := strings.Fields(sshDefaults["authorizedkeysfile"])
	for _, c := range []struct {
		in   string
		want []string
	}{
		{"", defaults},
		{"   ", defaults},
		{".ssh/authorized_keys", []string{".ssh/authorized_keys"}},
		{"none", nil},
		{"None", nil},
		{"NONE", nil},
		{" none ", nil},
		{".ssh/authorized_keys none", nil},
		{"NONE .ssh/authorized_keys", nil},
	} {
		if got := authorizedKeysFiles(c.in); strings.Join(got, "|") != strings.Join(c.want, "|") {
			t.Errorf("%q: %q, want %q", c.in, got, c.want)
		}
	}
}

func TestInspectLoginUsersCountsZeroForAuthorizedKeysFileNone(t *testing.T) {
	fs := writeFiles(t, map[string]string{
		"/etc/passwd":                        "root:x:0:0:root:/root:/bin/bash\nubuntu:x:1000:1000::/home/ubuntu:/bin/bash\nnobody:x:65534:65534::/nonexistent:/usr/sbin/nologin\n",
		"/etc/group":                         "root:x:0:\nubuntu:x:1000:\n",
		"/root/.ssh/authorized_keys":         "ssh-ed25519 AAAAC3Nza root\n",
		"/home/ubuntu/.ssh/authorized_keys":  "ssh-ed25519 AAAAC3Nza ubuntu\n",
		"/home/ubuntu/.ssh/authorized_keys2": "ssh-ed25519 AAAAC3Nza second\n",
	})
	in := New(Deps{FS: fs})
	for _, keysFile := range []string{"none", "None", "NONE", " none ", ".ssh/authorized_keys none"} {
		users, err := in.loginUsers(keysFile)
		if err != nil {
			t.Fatal(err)
		}
		if len(users) != 2 {
			t.Fatalf("%q: users %+v", keysFile, users)
		}
		for _, u := range users {
			if u.AuthorizedKeys != 0 {
				t.Errorf("%q: %s has %d authorized keys, want 0", keysFile, u.Name, u.AuthorizedKeys)
			}
		}
	}
	for _, keysFile := range []string{"", "   "} {
		users, err := in.loginUsers(keysFile)
		if err != nil {
			t.Fatal(err)
		}
		got := map[string]int{}
		for _, u := range users {
			got[u.Name] = u.AuthorizedKeys
		}
		if got["root"] != 1 || got["ubuntu"] != 2 {
			t.Errorf("%q: default fallback counts %v", keysFile, got)
		}
	}
}

func TestInspectSSHWithAuthorizedKeysFileNoneCountsNoKeys(t *testing.T) {
	fs := writeFiles(t, map[string]string{
		"/etc/passwd":                "root:x:0:0:root:/root:/bin/bash\nubuntu:x:1000:1000::/home/ubuntu:/bin/bash\n",
		"/etc/group":                 "root:x:0:\nubuntu:x:1000:\n",
		"/root/.ssh/authorized_keys": "ssh-ed25519 AAAAC3Nza root\n",
		"/usr/sbin/sshd":             "",
	})
	f := (&runnertest.Fake{}).On("/usr/sbin/sshd -T", runner.Result{Stdout: []byte("port 22\nauthorizedkeysfile None\npasswordauthentication yes\n")})
	in := New(Deps{Runner: f, FS: fs, OwnerUID: os.Getuid()})
	r := &Report{}
	if err := in.ssh(context.Background(), r); err != nil {
		t.Fatal(err)
	}
	for _, u := range r.SSH.Users {
		if u.AuthorizedKeys != 0 {
			t.Errorf("%s has %d authorized keys, want 0 with AuthorizedKeysFile None", u.Name, u.AuthorizedKeys)
		}
	}
}
