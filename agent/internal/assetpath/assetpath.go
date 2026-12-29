// Package assetpath validates repository-relative asset paths shared by the agent and forest-builder.
package assetpath

import "strings"

// ValidAssetPath reports whether p is a relative repository path without ".", ".." or empty segments, backslashes
// or control characters (any other name, e.g. "logo@2x.png" or "my file.txt", is fine). Same rule as the control
// plane.
func ValidAssetPath(p string) bool {
	if p == "" || len(p) > 512 || strings.HasPrefix(p, "/") || strings.ContainsRune(p, '\\') {
		return false
	}
	for _, r := range p {
		if r < 0x20 || r == 0x7f {
			return false
		}
	}
	for _, seg := range strings.Split(p, "/") {
		if seg == "" || seg == "." || seg == ".." {
			return false
		}
	}
	return true
}
