package dbhelper

import (
	"context"
	"fmt"
	"strconv"
	"strings"
)

// Stats is `forest-db stats`: the open client connections and the server's limit ({"connections": n,
// "max_connections": m}), polled by the agent for the heartbeat (the control plane alerts above 80%). Postgres counts
// pg_stat_activity's client backends; MySQL/MariaDB SHOW GLOBAL STATUS Threads_connected and @@max_connections;
// Redis/Valkey INFO clients (connected_clients, maxclients).
func (h *Helper) Stats(ctx context.Context) error {
	used, limit, err := h.connections(ctx)
	if err != nil {
		return err
	}
	return h.result(map[string]any{"connections": used, "max_connections": limit})
}

func (h *Helper) connections(ctx context.Context) (int64, int64, error) {
	switch {
	case h.Engine == Postgres:
		out, err := h.pgExec(ctx, "postgres", "SELECT (SELECT count(*) FROM pg_stat_activity WHERE backend_type = 'client backend') || '|' || current_setting('max_connections');")
		if err != nil {
			return 0, 0, err
		}
		return pair(out, "|")
	case h.Engine.mysqlFamily():
		// SHOW GLOBAL STATUS, not performance_schema.global_status: performance_schema is off below 1 GiB (and by
		// default on MariaDB), which leaves that table empty.
		out, err := h.myExec(ctx, "SHOW GLOBAL STATUS LIKE 'Threads_connected';\nSELECT 'max_connections', @@max_connections;\n")
		if err != nil {
			return 0, 0, err
		}
		used, ok1 := tabField(out, "Threads_connected")
		limit, ok2 := tabField(out, "max_connections")
		if !ok1 || !ok2 {
			return 0, 0, fmt.Errorf("stats: unexpected output %q", firstLine(out))
		}
		return used, limit, nil
	case h.Engine.kv():
		// INFO clients carries maxclients since Redis 7 (and on Valkey): CONFIG is denied to the default user.
		clients, err := h.kvCmd(ctx, "INFO", "clients")
		if err != nil {
			return 0, 0, err
		}
		used, ok1 := infoField(clients, "connected_clients")
		limit, ok2 := infoField(clients, "maxclients")
		if !ok1 || !ok2 {
			return 0, 0, fmt.Errorf("stats: unexpected output %q", firstLine(clients))
		}
		return used, limit, nil
	}
	return 0, 0, unsupported(h.Engine, "stats")
}

// tabField reads the value of a "name<TAB>value" line (mysql -N -B output).
func tabField(out, name string) (int64, bool) {
	for _, l := range lines(out) {
		if k, v, ok := strings.Cut(l, "\t"); ok && k == name {
			n, err := strconv.ParseInt(strings.TrimSpace(v), 10, 64)
			return n, err == nil
		}
	}
	return 0, false
}

func pair(out, sep string) (int64, int64, error) {
	a, b, ok := strings.Cut(strings.TrimSpace(firstLine(out)), sep)
	if !ok {
		return 0, 0, fmt.Errorf("stats: unexpected output %q", firstLine(out))
	}
	x, err1 := strconv.ParseInt(strings.TrimSpace(a), 10, 64)
	y, err2 := strconv.ParseInt(strings.TrimSpace(b), 10, 64)
	if err1 != nil || err2 != nil {
		return 0, 0, fmt.Errorf("stats: unexpected output %q", firstLine(out))
	}
	return x, y, nil
}

// infoField reads "name:value" from Redis INFO output.
func infoField(info, name string) (int64, bool) {
	for _, l := range lines(info) {
		if k, v, ok := strings.Cut(l, ":"); ok && k == name {
			n, err := strconv.ParseInt(strings.TrimSpace(v), 10, 64)
			return n, err == nil
		}
	}
	return 0, false
}
