package edge

import (
	"fmt"
	"sort"
	"strings"
)

const siteRoutePrefix = "forest-site-"

type configRouteRef struct {
	serverName string
	route      obj
	loggers    obj
}

type coveredRoute struct {
	entryID string
	route   obj
	handler obj
}

// findConfigRoutes indexes every top-level HTTP route carrying an @id by that id.
func findConfigRoutes(cfg any) map[string]configRouteRef {
	out := map[string]configRouteRef{}
	root, ok := cfg.(map[string]any)
	if !ok {
		return out
	}
	apps, _ := root["apps"].(map[string]any)
	httpApp, _ := apps["http"].(map[string]any)
	servers, _ := httpApp["servers"].(map[string]any)
	for serverName, s := range servers {
		srv, ok := s.(map[string]any)
		if !ok {
			continue
		}
		var loggers obj
		if logs, ok := srv["logs"].(map[string]any); ok {
			if names, ok := logs["logger_names"].(map[string]any); ok {
				loggers = names
			}
		}
		routes, _ := srv["routes"].([]any)
		for _, raw := range routes {
			route, ok := raw.(map[string]any)
			if !ok {
				continue
			}
			if id, ok := route["@id"].(string); ok && id != "" {
				out[id] = configRouteRef{serverName: serverName, route: route, loggers: loggers}
			}
		}
	}
	return out
}

// upstreamHandlerInRoute finds the marked reverse_proxy handler with id inside route.
func upstreamHandlerInRoute(route obj, id string) obj {
	node := findConfigObject(route, id)
	if node == nil || node["handler"] != "reverse_proxy" {
		return nil
	}
	return node
}

func isNumericGroupSuffix(suffix string) bool {
	if suffix == "" || suffix[0] == '0' {
		return false
	}
	for _, r := range suffix {
		if r < '0' || r > '9' {
			return false
		}
	}
	return true
}

func routeMatchHosts(route obj) []string {
	var hosts []string
	sets, ok := route["match"].([]any)
	if !ok {
		return hosts
	}
	for _, set := range sets {
		matcher, ok := set.(map[string]any)
		if !ok {
			continue
		}
		switch values := matcher["host"].(type) {
		case []any:
			for _, value := range values {
				if host, ok := value.(string); ok {
					hosts = append(hosts, host)
				}
			}
		case []string:
			hosts = append(hosts, values...)
		}
	}
	return hosts
}

func routeLoggerNames(ref configRouteRef) map[string]bool {
	names := map[string]bool{}
	for _, host := range routeMatchHosts(ref.route) {
		switch values := ref.loggers[host].(type) {
		case []any:
			for _, value := range values {
				if name, ok := value.(string); ok && name != "" {
					names[name] = true
				}
			}
		case []string:
			for _, value := range values {
				if value != "" {
					names[value] = true
				}
			}
		case string:
			if values != "" {
				names[values] = true
			}
		}
	}
	return names
}

func sameNameSet(a, b map[string]bool) bool {
	if len(a) != len(b) {
		return false
	}
	for name := range a {
		if !b[name] {
			return false
		}
	}
	return true
}

// sameCompilerServer reports whether two route refs belong to the same edge server's listener set: the HTTPS server
// ("forest") and the plain HTTP server ("forest_http") are two listeners of one compiled server config. Other
// listener names are not siblings.
func sameCompilerServer(a, b string) bool {
	if a == b {
		return true
	}
	isForest := func(name string) bool { return name == "forest" || name == "forest_http" }
	return isForest(a) && isForest(b)
}

// coveredSiteRoutes returns the requested route and its compiler-emitted numeric TLS group siblings
// (<routeID>-<n>) on the same edge server (across both Forest listeners), verifying each still has its marked
// reverse_proxy upstream handler. When the server maps routed hosts to access loggers, a sibling must map to the same
// logger (its compiler site slug): this avoids adopting an independent route that merely shares the numeric-looking
// id. Compose service routes (-svc-) and other suffixes are never siblings.
func coveredSiteRoutes(cfg any, routeID string) ([]coveredRoute, error) {
	baseRouteID := RouteID(routeID)
	refs := findConfigRoutes(cfg)
	base, ok := refs[baseRouteID]
	if !ok {
		return nil, fmt.Errorf("unknown edge route %q", routeID)
	}
	baseHandler := upstreamHandlerInRoute(base.route, UpstreamsID(routeID))
	if baseHandler == nil {
		return nil, fmt.Errorf("edge route %q has no marked reverse_proxy upstream handler", routeID)
	}
	baseLoggers := routeLoggerNames(base)
	baseHasLoggers := len(baseLoggers) > 0

	covered := []coveredRoute{{entryID: routeID, route: base.route, handler: baseHandler}}
	prefix := baseRouteID + "-"
	var siblings []string
	for id := range refs {
		if !strings.HasPrefix(id, prefix) {
			continue
		}
		if isNumericGroupSuffix(strings.TrimPrefix(id, prefix)) {
			siblings = append(siblings, id)
		}
	}
	sort.Strings(siblings)

	for _, id := range siblings {
		ref := refs[id]
		if !sameCompilerServer(ref.serverName, base.serverName) {
			continue
		}
		entryID := strings.TrimPrefix(id, siteRoutePrefix)
		handler := upstreamHandlerInRoute(ref.route, UpstreamsID(entryID))
		if handler == nil {
			continue // not a swappable compiler site group (e.g. static route with a numeric-looking id)
		}
		if baseHasLoggers {
			loggers := routeLoggerNames(ref)
			if len(loggers) == 0 || !sameNameSet(baseLoggers, loggers) {
				continue // independent route with a different site slug
			}
		}
		covered = append(covered, coveredRoute{entryID: entryID, route: ref.route, handler: handler})
	}
	return covered, nil
}

// markedFallbackHandlers returns the fallback upstream handlers for each covered site route, refusing any covered
// route whose fallback route exists without the current swap marker.
func markedFallbackHandlers(cfg any, covered []coveredRoute) ([]obj, error) {
	refs := findConfigRoutes(cfg)
	var handlers []obj
	for _, group := range covered {
		ref, ok := refs[FallbackRouteID(group.entryID)]
		if !ok {
			continue
		}
		handler := upstreamHandlerInRoute(ref.route, FallbackUpstreamsID(group.entryID))
		if handler == nil {
			return nil, fmt.Errorf("edge route %q has a fallback route without an upstream swap marker", group.entryID)
		}
		handlers = append(handlers, handler)
	}
	return handlers, nil
}
