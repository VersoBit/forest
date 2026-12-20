# forest-agent (servers), forest (CLI), forest-builder (build worker), forest-db (inside the database images,
# images/db), forest-restore (decrypts backups offline, docs/BACKUPS.md), forest-relay (terminal relay, in the
# control-plane image; docs/plans/CONSOLE.md). Zero CGO, static, stripped.
VERSION ?= $(shell git describe --tags --always --dirty 2>/dev/null || echo dev)
LDFLAGS := -s -w -buildid= -X github.com/VersoBit/forest/agent/internal/version.Version=$(VERSION)
GOFLAGS := -trimpath

AGENT_PLATFORMS   := linux-amd64 linux-arm64
CLI_PLATFORMS     := darwin-amd64 darwin-arm64 linux-amd64 linux-arm64
BUILDER_PLATFORMS := linux-amd64 linux-arm64
DBHELPER_PLATFORMS := linux-amd64 linux-arm64
RESTORE_PLATFORMS := darwin-amd64 darwin-arm64 linux-amd64 linux-arm64
RELAY_PLATFORMS   := linux-amd64 linux-arm64

BINARIES := $(foreach p,$(AGENT_PLATFORMS),bin/forest-agent-$(p)) \
            $(foreach p,$(CLI_PLATFORMS),bin/forest-$(p)) \
            $(foreach p,$(BUILDER_PLATFORMS),bin/forest-builder-$(p)) \
            $(foreach p,$(DBHELPER_PLATFORMS),bin/forest-db-$(p)) \
            $(foreach p,$(RESTORE_PLATFORMS),bin/forest-restore-$(p)) \
            $(foreach p,$(RELAY_PLATFORMS),bin/forest-relay-$(p))

.PHONY: build agent cli builder dbhelper restore relay test vet clean sizes

build: $(BINARIES)
	@$(MAKE) --no-print-directory sizes

agent: $(foreach p,$(AGENT_PLATFORMS),bin/forest-agent-$(p))
cli: $(foreach p,$(CLI_PLATFORMS),bin/forest-$(p))
builder: $(foreach p,$(BUILDER_PLATFORMS),bin/forest-builder-$(p))
dbhelper: $(foreach p,$(DBHELPER_PLATFORMS),bin/forest-db-$(p))
restore: $(foreach p,$(RESTORE_PLATFORMS),bin/forest-restore-$(p))
relay: $(foreach p,$(RELAY_PLATFORMS),bin/forest-relay-$(p))

# $(call gobuild,<cmd dir>,<os-arch>)
define gobuild
	@mkdir -p bin
	CGO_ENABLED=0 GOOS=$(word 1,$(subst -, ,$(2))) GOARCH=$(word 2,$(subst -, ,$(2))) \
		go build $(GOFLAGS) -ldflags '$(LDFLAGS)' -o $@ ./cmd/$(1)
endef

# Static pattern rules: forest-builder-*, forest-db-*, forest-restore-*, forest-relay-* and forest-agent-* must not fall
# into the forest-% CLI rule.
# <binary>.version: the version the control plane announces when it serves this build (agent upgrades).
$(foreach p,$(AGENT_PLATFORMS),bin/forest-agent-$(p)): bin/forest-agent-%: FORCE
	$(call gobuild,forest-agent,$*)
	@echo '$(VERSION)' > $@.version

$(foreach p,$(BUILDER_PLATFORMS),bin/forest-builder-$(p)): bin/forest-builder-%: FORCE
	$(call gobuild,forest-builder,$*)

$(foreach p,$(DBHELPER_PLATFORMS),bin/forest-db-$(p)): bin/forest-db-%: FORCE
	$(call gobuild,forest-db,$*)

$(foreach p,$(RESTORE_PLATFORMS),bin/forest-restore-$(p)): bin/forest-restore-%: FORCE
	$(call gobuild,forest-restore,$*)

$(foreach p,$(RELAY_PLATFORMS),bin/forest-relay-$(p)): bin/forest-relay-%: FORCE
	$(call gobuild,forest-relay,$*)

$(foreach p,$(CLI_PLATFORMS),bin/forest-$(p)): bin/forest-%: FORCE
	$(call gobuild,forest,$*)

sizes:
	@ls -l bin/ | awk 'NR>1 && $$9 !~ /\.version$$/ {printf "%-30s %6.2f MB\n", $$9, $$5/1048576}'

test:
	go test ./...

vet:
	go vet ./...

clean:
	rm -rf bin

FORCE:
