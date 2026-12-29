package builder

import (
	"fmt"
	"net/url"
)

// Control-plane endpoints used by `forest-builder serve`. All paths live here so they are easy to adjust
// while the Builds module API is being built. Authenticated with `Authorization: Bearer <builder token>`.
const (
	// HeaderBuilderFeatures advertises optional job fields this poller can decode. Builders supporting the
	// node_version field send "runtime.node26"; older pollers omit it and the control plane keeps those jobs queued
	// for a supporting poller. Panels that predate the header ignore it.
	HeaderBuilderFeatures = "X-Forest-Builder-Features"
	// BuilderFeatureNode26 is advertised when the poller supports decoding jobs carrying node_version. Old pollers
	// omit it and the control plane keeps those jobs queued for a supporting poller; older binaries cannot be relied
	// on to reject node_version themselves.
	BuilderFeatureNode26 = "runtime.node26"

	// PathNextBuild long-polls for the next build job: 200 + Job JSON, or 204 when none is queued.
	// Query: wait=<seconds>, builder=<name>, run=<run id of this process> (builds an earlier run claimed are
	// failed by the control plane: the process that ran them is gone). Header: X-Forest-Builder-Features.
	PathNextBuild = "/api/internal/builds/next"
	// PathBuildEvents receives batched NDJSON events (event.schema.json) for a build: POST.
	pathBuildEvents = "/api/internal/builds/%s/events"
	// pathBuildHeartbeat is POSTed every HeartbeatInterval while a build runs: 204, or 410 when the build is over on
	// the control plane (cancelled, reaped, timed out) and must be aborted.
	pathBuildHeartbeat = "/api/internal/builds/%s/heartbeat"
)

// HeartbeatPath returns the heartbeat path for a build.
func HeartbeatPath(buildID string) string {
	return fmt.Sprintf(pathBuildHeartbeat, url.PathEscape(buildID))
}

// EventsPath returns the event ingestion path for a build.
func EventsPath(buildID string) string {
	return fmt.Sprintf(pathBuildEvents, url.PathEscape(buildID))
}
