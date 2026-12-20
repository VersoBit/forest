package agent

import (
	"fmt"
	"strings"
	"testing"

	"github.com/santhosh-tekuri/jsonschema/v6"

	"github.com/VersoBit/forest/agent/internal/commands"
)

func TestNode26CommandSchemaFieldsAndCompat(t *testing.T) {
	c := compiler(t)
	sha := strings.Repeat("a", 64)
	sri := "sha512-" + strings.Repeat("A", 86) + "=="
	installSchema, err := c.Compile(idBase + "commands/runtime.node.install.schema.json")
	if err != nil {
		t.Fatal(err)
	}
	provisionSchema, err := c.Compile(idBase + "commands/provision.apply.schema.json")
	if err != nil {
		t.Fatal(err)
	}
	reg, cleanup := buildTestRegistry(t)
	defer cleanup()
	installExec, _ := reg.Get("runtime.node.install")
	provisionExec, _ := reg.Get("provision.apply")

	validate := func(t *testing.T, sch *jsonschema.Schema, ex commands.Executor, payload string) {
		t.Helper()
		v, err := jsonschema.UnmarshalJSON(strings.NewReader(payload))
		if err != nil {
			t.Fatal(err)
		}
		if err := sch.Validate(v); err != nil {
			t.Fatalf("schema rejected valid payload: %v\n%s", err, payload)
		}
		if err := ex.(commands.PayloadChecker).CheckPayload([]byte(payload)); err != nil {
			t.Fatalf("executor decode rejected: %v\n%s", err, payload)
		}
	}
	reject := func(t *testing.T, sch *jsonschema.Schema, payload string) {
		t.Helper()
		v, _ := jsonschema.UnmarshalJSON(strings.NewReader(payload))
		if sch.Validate(v) == nil {
			t.Fatalf("schema accepted invalid payload: %s", payload)
		}
	}

	install := fmt.Sprintf(`{
		"version":"26.15.1","sha256":"%s","default":false,"mirror":"https://nodejs.org/dist",
		"npm_version":"12.2.3","npm_sha256":"%s","npm_integrity":"%s","npm_mirror":"https://registry.npmjs.org",
		"corepack_version":"0.37.0","corepack_sha256":"%s","corepack_integrity":"%s","corepack_mirror":"https://registry.npmjs.org"
	}`, sha, sha, sri, sha, sri)
	validate(t, installSchema, installExec, install)
	validate(t, installSchema, installExec, `{"version":"22.11.0","default":true}`)

	reject(t, installSchema, `{"version":"26.15.1","npm_version":"12.2.3","npm_sha256":"nope"}`)
	reject(t, installSchema, fmt.Sprintf(`{"version":"26.15.1","npm_version":"12.2.3","npm_sha256":"%s","corepack_version":"0.37.0","corepack_sha256":"%s","npm_integrity":"md5-x"}`, sha, sha))
	reject(t, installSchema, fmt.Sprintf(`{"version":"26.15.1","corepack_version":"0.37","corepack_sha256":"%s"}`, sha))
	reject(t, installSchema, `{"version":"26.15.1","bogus":true}`)
	reject(t, installSchema, `{"version":"26.15.1"}`)
	reject(t, installSchema, fmt.Sprintf(`{"version":"26.15.1","npm_version":"12.2.3","npm_sha256":"%s"}`, sha))
	reject(t, installSchema, fmt.Sprintf(`{"version":"26.15.1","corepack_version":"0.37.0","corepack_sha256":"%s"}`, sha))
	reject(t, installSchema, fmt.Sprintf(`{"version":"22.11.0","npm_version":"12.2.3","npm_sha256":"%s"}`, sha))
	reject(t, installSchema, `{"version":"22.11.0","npm_mirror":"https://registry.npmjs.org"}`)

	plan := fmt.Sprintf(`{"runtimes":{"node":{
		"versions":["26.15.1"],"default":"26.15.1","mirror":"https://nodejs.org/dist",
		"sha256":{"26.15.1":{"amd64":"%s","arm64":"%s"}},
		"toolchains":{"26.15.1":{"npm_version":"12.2.3","npm_sha256":"%s","npm_integrity":"%s","corepack_version":"0.37.0","corepack_sha256":"%s","corepack_integrity":"%s"}}
	}}}`, sha, sha, sha, sri, sha, sri)
	validate(t, provisionSchema, provisionExec, plan)
	validate(t, provisionSchema, provisionExec, `{"runtimes":{"node":{"versions":["22.20.0"],"default":"22.20.0"}}}`)

	reject(t, provisionSchema, fmt.Sprintf(`{"runtimes":{"node":{"versions":["26.15.1"],"sha256":{"v26.15.1":{"amd64":"%s"}}}}}`, sha))
	reject(t, provisionSchema, `{"runtimes":{"node":{"versions":["26.15.1"],"sha256":{"26.15.1":{"amd64":"nope"}}}}}`)
	reject(t, provisionSchema, `{"runtimes":{"node":{"versions":["26.15.1"],"toolchains":{"26.15.1":{"npm_version":"12.2.3","unknown":1}}}}}`)
	reject(t, provisionSchema, fmt.Sprintf(`{"runtimes":{"node":{"versions":["26.15.1"],"toolchains":{"26.15.1":{"npm_version":"12.2.3","npm_sha256":"%s"}}}}}`, sha))
	reject(t, provisionSchema, fmt.Sprintf(`{"runtimes":{"node":{"versions":["26.15.1"],"toolchains":{"26.15.1":{"npm_version":"12.2.3","npm_sha256":"%s","corepack_version":"0.37.0"}}}}}`, sha))
}
