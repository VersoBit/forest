// Package dockerutil holds small Docker reference and credentials helpers shared by the agent and forest-builder.
package dockerutil

import (
	"encoding/base64"
	"encoding/json"
	"strings"
)

// ImageRepo strips a tag/digest from an image reference (keeping a registry port).
func ImageRepo(ref string) string {
	if i := strings.Index(ref, "@"); i >= 0 {
		ref = ref[:i]
	}
	slash := strings.LastIndex(ref, "/")
	if i := strings.LastIndex(ref, ":"); i > slash {
		ref = ref[:i]
	}
	return ref
}

// AuthConfig returns the Docker config.json content carrying basic-auth credentials for server.
func AuthConfig(server, username, password string) []byte {
	b, _ := json.Marshal(map[string]any{"auths": map[string]any{server: map[string]string{
		"auth": base64.StdEncoding.EncodeToString([]byte(username + ":" + password)),
	}}})
	return b
}
