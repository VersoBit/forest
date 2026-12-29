package inspect

import (
	"context"
	"io"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
)

// SSH is the sshd configuration that matters for hardening without a lockout.
type SSH struct {
	// DropIns are the sshd_config.d/*.conf files in the order sshd reads them, with the settings each one sets.
	DropIns []SSHDropIn `json:"drop_ins"`
	// Effective values (lowercase keys of `sshd -T`): passwordauthentication, permitrootlogin, port,
	// pubkeyauthentication, kbdinteractiveauthentication.
	Effective map[string]string `json:"effective"`
	// EffectiveSource is "sshd -T", or "files" when sshd -T could not run and the files were read instead.
	EffectiveSource string      `json:"effective_source"`
	Users           []LoginUser `json:"users"`
}

// SSHDropIn is one sshd_config.d file.
type SSHDropIn struct {
	File     string            `json:"file"`
	Settings map[string]string `json:"settings"`
}

// LoginUser is a user who can log in over SSH (root, and UID ≥ 1000 with a login shell).
type LoginUser struct {
	Name           string `json:"name"`
	UID            int    `json:"uid"`
	AuthorizedKeys int    `json:"authorized_keys"` // public keys in the user's authorized_keys files
	// Groups are the primary and supplementary groups (for AllowGroups / DenyGroups).
	Groups []string `json:"groups,omitempty"`
}

// sshKeys are the sshd settings the report tracks.
var sshKeys = map[string]bool{"passwordauthentication": true, "permitrootlogin": true, "port": true, "pubkeyauthentication": true, "kbdinteractiveauthentication": true, "authorizedkeysfile": true,
	"allowusers": true, "denyusers": true, "allowgroups": true, "denygroups": true}

// sshLists are keywords sshd -T prints once per entry; their values are joined with spaces.
var sshLists = map[string]bool{"port": true, "allowusers": true, "denyusers": true, "allowgroups": true, "denygroups": true}

const sshdConfig = "/etc/ssh/sshd_config"

func (in *Inspector) ssh(ctx context.Context, r *Report) error {
	s := SSH{DropIns: []SSHDropIn{}, Users: []LoginUser{}}
	files := in.dropIns()
	for _, f := range files {
		b, err := in.d.FS.ReadFile(f)
		if err != nil {
			continue
		}
		s.DropIns = append(s.DropIns, SSHDropIn{File: f, Settings: ParseSSHDConfig(string(b))})
	}
	// sshd -T needs the privilege separation directory, which only exists once sshd has run; inspecting never
	// creates it, so fall back to reading the files the way sshd does.
	if out, err := in.output(ctx, "sshd", "-T"); err == nil {
		s.Effective = ParseSSHDT(out)
		s.EffectiveSource = "sshd -T"
	} else {
		main, _ := in.d.FS.ReadFile(sshdConfig)
		s.Effective = EffectiveFromFiles(string(main), s.DropIns)
		s.EffectiveSource = "files"
	}
	users, err := in.loginUsers(s.Effective["authorizedkeysfile"])
	s.Users = users
	delete(s.Effective, "authorizedkeysfile")
	r.SSH = s
	return err
}

func (in *Inspector) dropIns() []string {
	ents, err := os.ReadDir(in.d.FS.P("/etc/ssh/sshd_config.d"))
	if err != nil {
		return nil
	}
	var files []string
	for _, e := range ents {
		if !e.IsDir() && strings.HasSuffix(e.Name(), ".conf") {
			files = append(files, "/etc/ssh/sshd_config.d/"+e.Name())
		}
	}
	sort.Strings(files) // sshd expands the Include glob in lexical order
	return files
}

// ParseSSHDConfig returns the first value of each tracked keyword (lowercase) before any Match block.
func ParseSSHDConfig(content string) map[string]string {
	out := map[string]string{}
	for _, line := range strings.Split(content, "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		k, v := splitKeyword(line)
		if k == "match" {
			break
		}
		if sshKeys[k] {
			if _, ok := out[k]; !ok {
				out[k] = v
			}
		}
	}
	return out
}

func splitKeyword(line string) (string, string) {
	i := strings.IndexAny(line, " \t=")
	if i < 0 {
		return strings.ToLower(line), ""
	}
	return strings.ToLower(line[:i]), strings.Trim(strings.TrimSpace(line[i+1:]), "=\" \t")
}

// ParseSSHDT parses `sshd -T` (lowercase "keyword value" lines) for the tracked keywords; list keywords (port, allow/deny users and groups) are joined.
func ParseSSHDT(out string) map[string]string {
	eff := map[string]string{}
	for _, line := range strings.Split(out, "\n") {
		k, v, ok := strings.Cut(strings.TrimSpace(line), " ")
		if !ok || !sshKeys[k] {
			continue
		}
		if cur, seen := eff[k]; seen && sshLists[k] {
			eff[k] = cur + " " + v
			continue
		}
		eff[k] = v
	}
	return eff
}

// sshDefaults are OpenSSH's built-in values for the tracked keywords.
var sshDefaults = map[string]string{"passwordauthentication": "yes", "permitrootlogin": "prohibit-password", "port": "22", "pubkeyauthentication": "yes",
	"kbdinteractiveauthentication": "yes", "authorizedkeysfile": ".ssh/authorized_keys .ssh/authorized_keys2"}

// EffectiveFromFiles approximates `sshd -T`: sshd keeps the first value it reads; Ubuntu's sshd_config includes
// sshd_config.d/*.conf at its top, so the drop-ins (in order) come before the main file.
func EffectiveFromFiles(main string, dropIns []SSHDropIn) map[string]string {
	eff := map[string]string{}
	set := func(m map[string]string) {
		for k, v := range m {
			if _, ok := eff[k]; !ok {
				if k != "authorizedkeysfile" { // paths keep their case, as in sshd -T
					v = strings.ToLower(v)
				}
				eff[k] = v
			}
		}
	}
	for _, d := range dropIns {
		set(d.Settings)
	}
	set(ParseSSHDConfig(main))
	set(sshDefaults)
	return eff
}

// loginUsers lists root and the regular users with a login shell, counting their authorized keys.
func (in *Inspector) loginUsers(keysFile string) ([]LoginUser, error) {
	b, err := in.d.FS.ReadFile("/etc/passwd")
	if err != nil {
		return []LoginUser{}, err
	}
	files := authorizedKeysFiles(keysFile)
	groups := in.groups()
	users := []LoginUser{}
	for _, line := range strings.Split(string(b), "\n") {
		f := strings.Split(line, ":")
		if len(f) < 7 {
			continue
		}
		uid, err := strconv.Atoi(f[2])
		if err != nil || !(uid == 0 || (uid >= 1000 && uid < 65534)) || !loginShell(f[6]) {
			continue
		}
		u := LoginUser{Name: f[0], UID: uid, Groups: groups.of(f[0], f[3])}
		for _, p := range files {
			u.AuthorizedKeys += in.countKeys(expandKeysPath(p, f[0], f[5]))
		}
		users = append(users, u)
	}
	return users, nil
}

// authorizedKeysFiles returns the usable AuthorizedKeysFile entries: unset/empty falls back to OpenSSH's default,
// while the keyword none (any case, anywhere in the list) disables every keys file.
func authorizedKeysFiles(keysFile string) []string {
	fields := strings.Fields(keysFile)
	if len(fields) == 0 {
		return strings.Fields(sshDefaults["authorizedkeysfile"])
	}
	for _, f := range fields {
		if strings.EqualFold(f, "none") {
			return nil
		}
	}
	return fields
}

func loginShell(sh string) bool {
	return sh != "" && !strings.HasSuffix(sh, "/nologin") && !strings.HasSuffix(sh, "/false") && !strings.HasSuffix(sh, "/sync")
}

// expandKeysPath expands an AuthorizedKeysFile entry (%h, %u, %%; relative to the home directory).
func expandKeysPath(p, user, home string) string {
	p = strings.NewReplacer("%%", "%", "%h", home, "%u", user).Replace(p)
	if !strings.HasPrefix(p, "/") {
		p = strings.TrimRight(home, "/") + "/" + p
	}
	return p
}

// countKeys counts the public keys in an authorized_keys file without trusting it: the file is usually in a user's
// home, so a symlink (to /etc/shadow, a FIFO, a huge file) must not make root read something else or hang. Directories
// on the way may only be symlinks root owns, the file is opened with O_NOFOLLOW|O_NONBLOCK and must be a regular
// file, at most maxKeysFile bytes are read, and only lines holding a key type count (comments and other text never do).
func (in *Inspector) countKeys(path string) int {
	for _, dir := range ancestors(parentDir(path)) {
		fi, err := os.Lstat(in.d.FS.P(dir))
		if err != nil {
			return 0
		}
		if fi.Mode()&os.ModeSymlink != 0 && dir != "/" {
			if st, ok := fi.Sys().(*syscall.Stat_t); !ok || int(st.Uid) != in.d.OwnerUID {
				return 0
			}
		}
	}
	f, err := os.OpenFile(in.d.FS.P(path), os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return 0
	}
	defer f.Close()
	if fi, err := f.Stat(); err != nil || !fi.Mode().IsRegular() {
		return 0
	}
	b, err := io.ReadAll(io.LimitReader(f, maxKeysFile))
	if err != nil {
		return 0
	}
	n := 0
	for _, line := range strings.Split(string(b), "\n") {
		if IsKeyLine(line) {
			n++
		}
	}
	return n
}

// maxKeysFile bounds how much of an authorized_keys file is read.
const maxKeysFile = 1 << 20

var keyType = regexp.MustCompile(`^(ssh-(rsa|dss|ed25519)|ecdsa-sha2-nistp(256|384|521)|sk-(ssh-ed25519|ecdsa-sha2-nistp256)@openssh[.]com)$`)

// IsKeyLine reports whether an authorized_keys line holds a public key: after optional options, a known key type
// followed by its base64 blob.
func IsKeyLine(line string) bool {
	f := strings.Fields(strings.TrimSpace(line))
	if len(f) < 2 || strings.HasPrefix(f[0], "#") {
		return false
	}
	for i := 0; i < len(f)-1; i++ {
		if keyType.MatchString(f[i]) {
			return strings.HasPrefix(f[i+1], "AAAA")
		}
	}
	return false
}

func parentDir(p string) string {
	if i := strings.LastIndex(p, "/"); i > 0 {
		return p[:i]
	}
	return "/"
}
