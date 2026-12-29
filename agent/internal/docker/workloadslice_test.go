package docker

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/VersoBit/forest/agent/internal/localedge"
	"github.com/VersoBit/forest/agent/internal/runner"
)

// asControlPlaneHost makes the test run as the control-plane machine (agent.Build sets Local from local-edge.env).
func asControlPlaneHost(t *testing.T, slice string) {
	old := Local
	Local = localedge.Config{Enabled: true, Addr: "172.17.0.1", HTTPPort: 8080, HTTPSPort: 8443, Trust: "172.30.0.2/32", WorkloadSlice: slice}
	t.Cleanup(func() { Local = old })
}

func TestContainersGoUnderTheWorkloadSlice(t *testing.T) {
	s, e, _, _, _ := newSvc(t)
	fin, _ := exec1(t, s, "docker.run", RunPayload{Name: "redis-a", Image: "redis:7", Network: "host"})
	if c := e.containers[fin.Result.(RunResult).ContainerID]; c.body.HostConfig.CgroupParent != "" || c.body.HostConfig.NetworkMode != "host" {
		t.Fatalf("regular server changed: %+v", c.body.HostConfig)
	}
	asControlPlaneHost(t, "forest.slice")
	fin, _ = exec1(t, s, "docker.run", RunPayload{Name: "redis-b", Image: "redis:7"})
	if c := e.containers[fin.Result.(RunResult).ContainerID]; c.body.HostConfig.CgroupParent != "forest.slice" {
		t.Fatalf("cgroup parent %q", c.body.HostConfig.CgroupParent)
	}
	// Host networking is refused before anything is replaced.
	n := len(e.containers)
	fin, _ = exec1(t, s, "docker.run", RunPayload{Name: "redis-a", Image: "redis:7", Network: "host"})
	if !strings.Contains(fin.Error, "not allowed on the control-plane machine") || len(e.containers) != n || e.byName("redis-a") == nil {
		t.Fatalf("host network: %+v", fin)
	}
	sw := SwapPayload{Site: "shop", Image: "nginx:1", ContainerPort: 80, EdgeRouteID: "shop", Network: "host"}
	sw.Ports.Blue, sw.Ports.Green = 9001, 9002
	fin, _ = exec1(t, s, "deploy.container.swap", sw)
	if !strings.Contains(fin.Error, "not allowed on the control-plane machine") {
		t.Fatalf("swap host network: %+v", fin)
	}
}

const resolved = `{"name":"shop","services":{"web":{"image":"nginx","network_mode":"bridge"},"worker":{"image":"busybox"},"inc":{"image":"redis"}}}`

func TestComposeHostOverride(t *testing.T) {
	s, _, fr, _, root := newSvc(t)
	files := []ComposeFile{{Name: "compose.yaml", Content: "include: [more.yaml]\nservices:\n  web:\n    image: nginx\n"}}
	fin, _ := exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "shop", Directory: "/srv/r", Files: files})
	if fin.Error != "" || strings.Join(fr.Lines(), "|") != "docker compose -p shop -f compose.yaml up -d --pull missing --remove-orphans" {
		t.Fatalf("regular server changed: %+v %v", fin, fr.Lines())
	}

	asControlPlaneHost(t, "forest.slice")
	fr.Reset()
	fr.On("docker compose -p shop -f compose.yaml config --format json", runner.Result{Stdout: []byte(resolved)})
	fin, _ = exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "shop", Directory: "/srv/r", Files: files, Env: map[string]string{"TAG": "1"}})
	override := filepath.Join(root, "run/forest/env/compose-shop.host.yaml")
	calls := fr.Calls()
	if fin.Error != "" || len(calls) != 2 || calls[1].Line != "docker compose -p shop -f compose.yaml -f "+override+" up -d --pull missing --remove-orphans" {
		t.Fatalf("%+v %v", fin, fr.Lines())
	}
	if calls[0].Stdout != nil || strings.Join(calls[0].Env, ",") != "TAG=1" {
		t.Fatalf("config must not stream (secrets) and must see the deploy's env: %+v", calls[0].Cmd)
	}
	// Services from include: (resolved by compose) are covered too.
	b, _ := os.ReadFile(override)
	want := "{\n  \"services\": {\n    \"inc\": {\n      \"cgroup_parent\": \"forest.slice\"\n    },\n    \"web\": {\n      \"cgroup_parent\": \"forest.slice\"\n    },\n" +
		"    \"worker\": {\n      \"cgroup_parent\": \"forest.slice\"\n    }\n  }\n}\n"
	if string(b) != want {
		t.Fatalf("override:\n%s", b)
	}
	if st, _ := os.Stat(override); st.Mode().Perm() != 0o600 {
		t.Fatalf("override mode %v", st.Mode())
	}
}

func TestComposeRefusedOnTheControlPlaneHost(t *testing.T) {
	asControlPlaneHost(t, "forest.slice")
	files := []ComposeFile{{Name: "compose.yaml", Content: "services: {}\n"}}
	svc := func(s string) string { return `{"services":{"web":{"image":"nginx",` + s + `}}}` }
	for _, tc := range []struct{ name, cfg string }{
		{"network_mode host", svc(`"network_mode":"host"`)},
		{"pid host", svc(`"pid":"host"`)},
		{"ipc host", svc(`"ipc":"host"`)},
		{"userns_mode host", svc(`"userns_mode":"host"`)},
		{"cgroup host", svc(`"cgroup":"host"`)},
		{"privileged", svc(`"privileged":true`)},
		{"devices", svc(`"devices":[{"source":"/dev/kvm","target":"/dev/kvm","permissions":"rwm"}]`)},
		{"cap_add SYS_ADMIN", svc(`"cap_add":["NET_BIND_SERVICE","SYS_ADMIN"]`)},
		{"security_opt seccomp=unconfined", svc(`"security_opt":["seccomp=unconfined"]`)},
		{"security_opt apparmor:unconfined", svc(`"security_opt":["apparmor:unconfined"]`)},
		// The control plane's networks: by compose name, by an explicit name labelled with its project, external.
		{"network forest_backend (the control plane's)", `{"services":{"web":{"networks":{"b":null}}},"networks":{"b":{"name":"forest_backend","external":true}}}`},
		{"network cp-explicit (the control plane's)", `{"services":{"web":{"networks":{"b":null}}},"networks":{"b":{"name":"cp-explicit"}}}`},
		{"volume forest_pg-data (the control plane's)", `{"services":{"web":{"volumes":[{"type":"volume","source":"pg","target":"/d"}]}},"volumes":{"pg":{"name":"forest_pg-data","external":true}}}`},
		{"network_mode of container forest-db-1 (the control plane's)", svc(`"network_mode":"container:forest-db-1"`)},
		{"volumes_from of container forest-db-1 (the control plane's)", svc(`"volumes_from":["container:forest-db-1:ro"]`)},
		{"bind mount of /var/run/docker.sock", svc(`"volumes":[{"type":"bind","source":"/var/run/docker.sock","target":"/s"}]`)},
		{"bind mount of /", svc(`"volumes":[{"type":"bind","source":"/","target":"/h"}]`)},
		{"bind mount of /run", svc(`"volumes":[{"type":"bind","source":"/run","target":"/h"}]`)},
		{"bind mount of /opt/forest/state", svc(`"volumes":[{"type":"bind","source":"/opt/forest/state","target":"/h"}]`)},
		{"bind mount of /proc/1/root", svc(`"volumes":[{"type":"bind","source":"/proc/1/root","target":"/h"}]`)},
		{"bind mount of /srv/r/link", svc(`"volumes":[{"type":"bind","source":"/srv/r/link","target":"/h"}]`)},
		{"bind mount of /srv/r/dangling (through an unresolvable symlink)", svc(`"volumes":[{"type":"bind","source":"/srv/r/dangling","target":"/h"}]`)},
		{"name forest_x (the control plane's project)", ``},
		{"exit", ``},
	} {
		name, cfg := tc.name, tc.cfg
		t.Run(name, func(t *testing.T) {
			s, e, fr, _, root := newSvc(t)
			e.networks["forest_backend"], e.networks["cp-explicit"] = nil, nil
			e.networkLabels = map[string]map[string]string{"cp-explicit": {LabelComposeProject: "forest"}}
			addComposeContainer(e, "forest", "db", "postgres:17", "sha256:pg")
			// A link a container planted in the release directory, and one to a path that does not exist yet.
			os.MkdirAll(filepath.Join(root, "srv/r"), 0o755)
			os.MkdirAll(filepath.Join(root, "etc"), 0o755)
			os.Symlink("/etc", filepath.Join(root, "srv/r/link"))
			os.Symlink("/etc/new", filepath.Join(root, "srv/r/dangling"))
			project := "shop"
			if strings.HasPrefix(name, "name forest_x") {
				project, cfg = "forest_x", `{"services":{}}`
			}
			res := runner.Result{Stdout: []byte(cfg)}
			if cfg == "" {
				res = runner.Result{ExitCode: 1, Stderr: []byte("invalid compose file")}
			}
			fr.On("docker compose -p "+project+" -f compose.yaml config", res)
			fin, _ := exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: project, Directory: "/srv/r", Files: files})
			if fin.Error == "" || fr.Ran("docker compose -p "+project+" -f compose.yaml up") {
				t.Fatalf("deployed: %+v %v", fin, fr.Lines())
			}
			if cfg != "" && !strings.Contains(fin.Error, name+" is not allowed on the control-plane machine") {
				t.Fatalf("error %q", fin.Error)
			}
		})
	}
}

// What stays allowed: safe capabilities, the project's own networks and volumes, binds under its directory, a
// sibling service's namespace.
func TestComposeAllowedOnTheControlPlaneHost(t *testing.T) {
	asControlPlaneHost(t, "forest.slice")
	s, e, fr, _, _ := newSvc(t)
	e.networks["forest_backend"] = nil
	cfg := `{"services":{"web":{"cap_add":["NET_BIND_SERVICE","CAP_CHOWN"],"security_opt":["no-new-privileges:true"],` +
		`"networks":{"default":null},"volumes":[{"type":"bind","source":"/srv/r/data","target":"/d"},{"type":"volume","source":"db","target":"/v"},` +
		`{"type":"volume","target":"/anon"}]},"side":{"network_mode":"service:web","volumes_from":["web"]}},` +
		`"networks":{"default":{"name":"shop_default"}},"volumes":{"db":{"name":"shop_db"}}}`
	fr.On("docker compose -p shop -f compose.yaml config", runner.Result{Stdout: []byte(cfg)})
	fin, _ := exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "shop", Directory: "/srv/r", Files: []ComposeFile{{Name: "compose.yaml", Content: "services: {}\n"}}})
	if fin.Error != "" || !fr.Ran("docker compose -p shop -f compose.yaml -f ") {
		t.Fatalf("%+v %v", fin, fr.Lines())
	}
}

func TestDockerSiteRefusedOnTheControlPlaneHost(t *testing.T) {
	asControlPlaneHost(t, "forest.slice")
	s, e, _, _, _ := newSvc(t)
	e.networks["forest_backend"] = nil
	addComposeContainer(e, "forest", "db", "postgres:17", "sha256:pg")
	for want, p := range map[string]RunPayload{
		"network mode host": {Network: "host"},
		"network mode of container forest-db-1 (the control plane's)": {Network: "container:forest-db-1"},
		"network forest_backend (the control plane's)":                {Networks: []NetworkJoin{{Name: "forest_backend"}}},
		"network forest_edge (the control plane's)":                   {Network: "forest_edge"},
		"bind mount of /var/lib/docker/volumes":                       {Volumes: []VolumeSpec{{Source: "/var/lib/docker/volumes", Target: "/v"}}},
		"volume forest_pg-data (the control plane's)":                 {Volumes: []VolumeSpec{{Source: "forest_pg-data", Target: "/v"}}},
	} {
		p.Name, p.Image = "site-x", "nginx:1"
		fin, _ := exec1(t, s, "docker.run", p)
		if !strings.Contains(fin.Error, want+" is not allowed on the control-plane machine") {
			t.Errorf("%s: %q", want, fin.Error)
		}
	}
	fin, _ := exec1(t, s, "docker.run", RunPayload{Name: "site-ok", Image: "nginx:1", Volumes: []VolumeSpec{{Source: "/srv/forest/sites/x/data", Target: "/d"}}})
	if fin.Error != "" {
		t.Fatalf("allowed site refused: %s", fin.Error)
	}
}

// A compose service on network_mode cannot bypass the control plane's networks without declaring `networks:`.
func TestComposeNetworkModeCannotJoinTheControlPlane(t *testing.T) {
	asControlPlaneHost(t, "forest.slice")
	files := []ComposeFile{{Name: "compose.yaml", Content: "services: {}\n"}}
	svc := func(mode string) string {
		return `{"services":{"web":{"image":"nginx","network_mode":"` + mode + `"}}}`
	}
	for _, tc := range []struct {
		name, mode, want string
	}{
		{"forest_backend", "forest_backend", "network forest_backend (the control plane's)"},
		{"forest_default", "forest_default", "network forest_default (the control plane's)"},
		{"forest-edge", "forest-edge", "network forest-edge (the control plane's)"},
		{"environment network", "forest-env-01hzyenv000000000000000001", "network forest-env-01hzyenv000000000000000001 (the control plane's)"},
		{"uppercase forest", "FOREST-env-123", "network FOREST-env-123 (the control plane's)"},
		{"cp-explicit", "cp-explicit", "network cp-explicit (the control plane's)"},
	} {
		name, mode, want := tc.name, tc.mode, tc.want
		t.Run("network_mode "+name, func(t *testing.T) {
			s, e, fr, _, _ := newSvc(t)
			e.networks["forest_backend"], e.networks["cp-explicit"] = nil, nil
			e.networkLabels = map[string]map[string]string{"cp-explicit": {LabelComposeProject: "forest"}}
			fr.On("docker compose -p shop -f compose.yaml config", runner.Result{Stdout: []byte(svc(mode))})
			fin, _ := exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "shop", Directory: "/srv/r", Files: files})
			if fin.Error == "" || fr.Ran("docker compose -p shop -f compose.yaml up") {
				t.Fatalf("deployed: %+v %v", fin, fr.Lines())
			}
			if !strings.Contains(fin.Error, want+" is not allowed on the control-plane machine") {
				t.Fatalf("error %q", fin.Error)
			}
		})
	}
	for _, mode := range []string{"none", "bridge", "default", "service:web"} {
		t.Run("network_mode "+mode+" allowed", func(t *testing.T) {
			s, _, fr, _, _ := newSvc(t)
			fr.On("docker compose -p shop -f compose.yaml config", runner.Result{Stdout: []byte(svc(mode))})
			fin, _ := exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "shop", Directory: "/srv/r", Files: files})
			if fin.Error != "" {
				t.Fatalf("allowed network_mode %s refused: %+v", mode, fin)
			}
		})
	}
}

// A compose service may join an environment network only when the payload's JoinNetworks lists it, while a tenant
// project whose slug starts with forest- keeps its own generated network.
func TestComposeEnvironmentNetworkAndForestPrefixedProject(t *testing.T) {
	asControlPlaneHost(t, "forest.slice")
	const envNet = "forest-env-01hzyenv000000000000000001"
	files := []ComposeFile{{Name: "compose.yaml", Content: "services: {}\n"}}
	envCfg := `{"services":{"web":{"networks":{"n":null}}},"networks":{"n":{"name":"` + envNet + `","external":true}}}`

	// Unauthorized: the environment network is not in JoinNetworks.
	s, _, fr, _, _ := newSvc(t)
	fr.On("docker compose -p shop -f compose.yaml config", runner.Result{Stdout: []byte(envCfg)})
	fin, _ := exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "shop", Directory: "/srv/r", Files: files})
	if !strings.Contains(fin.Error, "network "+envNet+" (the control plane's) is not allowed on the control-plane machine") {
		t.Fatalf("error %q", fin.Error)
	}

	// Authorized: the override file attaches the environment network listed in JoinNetworks.
	s, _, fr, _, _ = newSvc(t)
	withDefault := `{"services":{"web":{"networks":{"default":null,"` + envNet + `":null}}},"networks":{"default":{"name":"shop_default"},"` + envNet + `":{"name":"` + envNet + `","external":true}}}`
	fr.On("docker compose -p shop -f compose.yaml config", runner.Result{Stdout: []byte(withDefault)})
	fin, _ = exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "shop", Directory: "/srv/r", Files: files, JoinNetworks: []string{envNet}})
	if fin.Error != "" {
		t.Fatalf("joined environment network refused: %+v %v", fin, fr.Lines())
	}

	// network_mode is never exempt, even for a network listed in JoinNetworks.
	s, _, fr, _, _ = newSvc(t)
	modeCfg := `{"services":{"web":{"image":"nginx","network_mode":"` + envNet + `"}}}`
	fr.On("docker compose -p shop -f compose.yaml config", runner.Result{Stdout: []byte(modeCfg)})
	fin, _ = exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "shop", Directory: "/srv/r", Files: files, JoinNetworks: []string{envNet}})
	if !strings.Contains(fin.Error, "network "+envNet+" (the control plane's) is not allowed on the control-plane machine") {
		t.Fatalf("network_mode error %q", fin.Error)
	}

	s, _, fr, _, _ = newSvc(t)
	ownCfg := `{"services":{"web":{"networks":{"default":null}}},"networks":{"default":{"name":"forest-demo_default"}}}`
	fr.On("docker compose -p forest-demo -f compose.yaml config", runner.Result{Stdout: []byte(ownCfg)})
	fin, _ = exec1(t, s, "docker.compose.up", ComposeUpPayload{Project: "forest-demo", Directory: "/srv/r", Files: files})
	if fin.Error != "" {
		t.Fatalf("own project network refused: %+v %v", fin, fr.Lines())
	}
}

func TestPruneSparesTheLocalEdgeProject(t *testing.T) {
	asControlPlaneHost(t, "")
	Local.ProjectName = "forestcp"
	t.Setenv("FOREST_PROJECT_NAME", "other")
	s, e, _, _, _ := newSvc(t)
	exec1(t, s, "docker.prune", map[string]any{"images": "none", "networks": false})
	if strings.Join(e.prunes, "|") != `containers {"label!":["com.docker.compose.project=forestcp"]}` {
		t.Fatalf("prunes %q", e.prunes)
	}
}
