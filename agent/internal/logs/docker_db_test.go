package logs

import (
	"net/http"
	"testing"
)

// A database container's log is the engine's (kind db.engine), queryable per instance (docs/plans/OBSERVABILITY.md
// phase 3).
func TestDockerFollowerDatabaseInstance(t *testing.T) {
	sink := fakeDockerFollower(t,
		map[string]any{"Id": "db0c0n7a1ner", "Names": []string{"/forest-db-01hzyinst00000000000000001"},
			"Labels": map[string]string{"forest.db.instance": "01hzyinst00000000000000001", "forest.db.engine": "postgres"}},
		nil, nil,
		func(w http.ResponseWriter, r *http.Request) {
			// A slow statement (with its literal) never reaches the sink: the observer ships it normalized.
			w.Write(frame(2, "2026-10-14T09:59:59Z 2026-10-14 09:59:59.000 UTC [7] app@shop LOG:  duration: 1500.0 ms  statement: SELECT 'secret'\n"))
			w.Write(frame(2, "2026-10-14T10:00:00Z 2026-10-14 10:00:00.000 UTC [1] LOG:  database system is ready to accept connections\n"))
			w.(http.Flusher).Flush()
			<-r.Context().Done()
		}, 1)
	sink.mu.Lock()
	defer sink.mu.Unlock()
	if len(sink.recs) != 1 {
		t.Fatalf("recs %+v", sink.recs)
	}
	r := sink.recs[0]
	if r.Service != "forest-db-01hzyinst00000000000000001" || r.Kind != "db.engine" || r.Attrs["forest.db.instance.id"] != "01hzyinst00000000000000001" || r.Site != "" {
		t.Fatalf("record %+v", r)
	}
}
