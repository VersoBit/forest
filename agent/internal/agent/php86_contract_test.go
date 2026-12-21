package agent

import (
	"strings"
	"testing"

	"github.com/santhosh-tekuri/jsonschema/v6"

	"github.com/VersoBit/forest/agent/internal/commands"
)

// Opt-in PHP 8.6 payloads, versioned FrankenPHP and the extended facts validate against their schemas and decode.
func TestPHP86ContractShapes(t *testing.T) {
	c := compiler(t)
	reg, cleanup := buildTestRegistry(t)
	defer cleanup()
	sum := strings.Repeat("a", 64)
	valid := map[string][]string{
		"runtime.php.install": {
			`{"version":"8.6","extensions":["mbstring","redis","igbinary","pgsql"],"fpm":false,"cli_default":false,"frankenphp":{"version":"1.14.2","sha256":"` + sum + `","mirror":"https://mirror.example.test/gh","ini":{"memory_limit":"512M"}}}`,
			`{"version":"8.6","fpm":false}`,
			`{"version":"8.5","extensions":["intl"],"fpm":true}`,
		},
		"runtime.frankenphp.configure": {
			`{"version":"1.14.2","sha256":"` + sum + `","php_version":"8.6","as_edge":false,"ini":{"memory_limit":"512M"}}`,
			`{"version":"1.13.6"}`,
			`{"version":"1.13.6","sha256":"` + sum + `","as_edge":true,"ini":{"memory_limit":"256M"}}`,
			`{"version":"1.13.6","as_edge":false}`,
		},
		"runtime.php.configure": {`{"version":"8.6","sapi":"all","ini":{"memory_limit":"512M"}}`},
		"runtime.fpm.pool":      {`{"php_version":"8.6","pool":"shop","user":"shop"}`},
		"provision.apply": {
			`{"runtimes":{"php":{"versions":["8.5","8.6"],"default":"8.5","extensions":["mbstring"],"fpm":true},"frankenphp":{"version":"1.13.6","sha256":"` + sum + `","versioned":[{"php_version":"8.6","version":"1.14.2","sha256":"` + sum + `","ini":{"memory_limit":"512M"}}]}}}`,
		},
	}
	for typ, payloads := range valid {
		sch, err := c.Compile(idBase + "commands/" + typ + ".schema.json")
		if err != nil {
			t.Fatal(err)
		}
		ex, _ := reg.Get(typ)
		for _, p := range payloads {
			v, _ := jsonschema.UnmarshalJSON(strings.NewReader(p))
			if err := sch.Validate(v); err != nil {
				t.Errorf("%s: valid payload rejected: %v", typ, err)
			}
			if err := ex.(commands.PayloadChecker).CheckPayload([]byte(p)); err != nil {
				t.Errorf("%s: valid payload does not decode: %v", typ, err)
			}
		}
	}

	invalid := []struct{ typ, body string }{
		{"runtime.php.install", `{"version":"8.7"}`},
		{"runtime.php.install", `{"version":"8.5","frankenphp":{"version":"1.14.2"}}`},
		{"runtime.php.install", `{"version":"8.4","fpm":false,"frankenphp":{"version":"1.14.2","sha256":"` + sum + `"}}`},
		{"runtime.frankenphp.configure", `{"version":"1.14.2","php_version":"8.5","as_edge":false}`},
		{"runtime.frankenphp.configure", `{"version":"1.14.2","php_version":"8.6"}`},
		{"runtime.frankenphp.configure", `{"version":"1.14.2","php_version":"8.6","as_edge":true}`},
		{"runtime.frankenphp.configure", `{"version":"1.14.2"}`},
		{"runtime.frankenphp.configure", `{"version":"v1.14.2","sha256":"` + sum + `","as_edge":false}`},
		{"runtime.php.configure", `{"version":"8.7","ini":{}}`},
		{"runtime.fpm.pool", `{"php_version":"8.7","pool":"shop","user":"shop"}`},
		{"provision.apply", `{"runtimes":{"php":{"versions":["8.7"],"default":"8.7"}}}`},
		{"provision.apply", `{"runtimes":{"frankenphp":{"version":"1.13.6","versioned":[{"php_version":"8.5","version":"1.13.6"}]}}}`},
	}
	for _, tc := range invalid {
		sch, err := c.Compile(idBase + "commands/" + tc.typ + ".schema.json")
		if err != nil {
			t.Fatal(err)
		}
		v, _ := jsonschema.UnmarshalJSON(strings.NewReader(tc.body))
		if sch.Validate(v) == nil {
			t.Errorf("%s: invalid payload accepted: %s", tc.typ, tc.body)
		}
	}

	fschema, err := c.Compile(idBase + "facts.schema.json")
	if err != nil {
		t.Fatal(err)
	}
	base := `{"hostname":"web-1","os":{"id":"ubuntu","version":"26.04"},"arch":"amd64","cpus":4,"memory_bytes":8589934592,"disk_bytes":107374182400,"agent_version":"dev","runtimes":{"php":["8.5","8.6"]},"php_available":["8.5","8.6"],"frankenphp":{"binary":"/usr/local/bin/frankenphp","version":"1.13.6","php_version":"8.5.13","versioned":[{"binary":"/opt/forest/frankenphp/1.14.2/frankenphp","version":"1.14.2","php_version":"8.6.1"}]}}`
	if v, _ := jsonschema.UnmarshalJSON(strings.NewReader(base)); fschema.Validate(v) != nil {
		t.Errorf("facts with frankenphp/php_available rejected: %v", fschema.Validate(v))
	}
	for _, body := range []string{
		`{"hostname":"w","os":{"id":"ubuntu","version":"26.04"},"arch":"amd64","cpus":1,"memory_bytes":1,"disk_bytes":1,"agent_version":"dev","frankenphp":{"binary":"/usr/local/bin/frankenphp","version":"1.13.6","php_version":"8.5","versioned":[]}}`,
		`{"hostname":"w","os":{"id":"ubuntu","version":"26.04"},"arch":"amd64","cpus":1,"memory_bytes":1,"disk_bytes":1,"agent_version":"dev","php_available":["8.6.1"]}`,
	} {
		v, _ := jsonschema.UnmarshalJSON(strings.NewReader(body))
		if fschema.Validate(v) == nil {
			t.Errorf("invalid facts accepted: %s", body)
		}
	}
}
