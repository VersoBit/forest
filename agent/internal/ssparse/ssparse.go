// Package ssparse parses `ss -H -ltnp` / `ss -H -lunp` listener output shared by the security audit and provision
// inspect.
package ssparse

import (
	"regexp"
	"strconv"
	"strings"
)

// ContainerProxies are the processes container runtimes listen with for published ports.
var ContainerProxies = map[string]bool{"docker-proxy": true, "rootlessport": true, "rootlesskit": true, "conmon": true, "slirp4netns": true, "pasta": true}

// Entry is one listening address and port with its owning process when ss shows one.
type Entry struct {
	Address string
	Port    int
	Process string
	PID     int
}

var ssUsers = regexp.MustCompile(`\(\("([^"]+)",pid=(\d+)`)

// Parse parses ss listener output: one Entry per address and port (the first process holding it).
func Parse(out string) []Entry {
	seen := map[string]bool{}
	var ls []Entry
	for _, line := range strings.Split(out, "\n") {
		f := strings.Fields(line)
		if len(f) < 5 {
			continue
		}
		local := f[3]
		i := strings.LastIndex(local, ":")
		if i < 0 {
			continue
		}
		port, err := strconv.Atoi(local[i+1:])
		if err != nil {
			continue
		}
		addr := strings.Trim(local[:i], "[]")
		if j := strings.Index(addr, "%"); j >= 0 {
			addr = addr[:j]
		}
		key := addr + "|" + strconv.Itoa(port)
		if seen[key] {
			continue
		}
		seen[key] = true
		e := Entry{Address: addr, Port: port}
		if m := ssUsers.FindStringSubmatch(line); m != nil {
			e.Process = m[1]
			e.PID, _ = strconv.Atoi(m[2])
		}
		ls = append(ls, e)
	}
	return ls
}
