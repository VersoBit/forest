package db

import (
	"bytes"
	"encoding/json"
	"strings"
	"testing"
	"time"

	"github.com/VersoBit/forest/agent/internal/dbhelper"
	"github.com/santhosh-tekuri/jsonschema/v6"
)

// pgStatement is one pg_stat_statements row as forest-db observe reports it: the same queryid (pg:42) for every row,
// with a counter key standing for its database (dbid), role (userid) and nesting level (toplevel).
func pgStatement(key, database string, calls int64, total float64) dbhelper.Statement {
	return dbhelper.Statement{
		ID: "pg:42", CounterKey: key, Database: database, Query: "SELECT * FROM orders WHERE id = $1",
		Calls: calls, TotalMS: total, MaxMS: total / float64(calls), Source: "pg_stat_statements",
	}
}

// Rows sharing a queryid but differing in dbid, userid or toplevel are separate counters: their deltas must not
// overwrite each other, and reordering the rows between passes changes nothing.
func TestStatementCounterIdentitySeparatesRows(t *testing.T) {
	st := &observed{}
	base := []dbhelper.Statement{
		pgStatement("dbid", "shop", 10, 100),
		pgStatement("userid", "other", 20, 200),
		pgStatement("toplevel", "shop", 30, 300),
	}
	if got := st.statements(base); len(got) != 0 {
		t.Fatalf("the baseline reported deltas: %+v", got)
	}

	next := []dbhelper.Statement{
		pgStatement("toplevel", "shop", 33, 330),
		pgStatement("dbid", "shop", 15, 150),
		pgStatement("userid", "other", 29, 290),
	}
	got := st.statements(next)
	if len(got) != 3 {
		t.Fatalf("statements %+v", got)
	}
	// Each row's own increase (the report is sorted by total time), never another row's counter.
	for _, s := range got {
		want, ok := map[int64]struct {
			total float64
			db    string
		}{3: {30, "shop"}, 5: {50, "shop"}, 9: {90, "other"}}[s.Calls]
		if !ok || s.TotalMS != want.total || s.Database != want.db {
			t.Errorf("%+v, want calls 3/5/9 with their own totals and databases", s)
		}
		if s.Fingerprint != "pg:42" {
			t.Errorf("fingerprint %q (the wire id stays pg:<queryid>)", s.Fingerprint)
		}
	}
}

// Helpers built before counter_key, and MySQL digests (which have no such collision), key their baselines by ID.
func TestStatementCounterIdentityFallsBackForOlderHelpers(t *testing.T) {
	st := &observed{}
	st.statements([]dbhelper.Statement{
		{ID: "pg:1", Database: "shop", Calls: 10, TotalMS: 10, Source: "pg_stat_statements"},
		{ID: "my:abc123", Database: "shop", Calls: 20, TotalMS: 20, Source: "digest"},
	})
	got := st.statements([]dbhelper.Statement{
		{ID: "my:abc123", Database: "shop", Calls: 25, TotalMS: 30, Source: "digest"},
		{ID: "pg:1", Database: "shop", Calls: 14, TotalMS: 15, Source: "pg_stat_statements"},
	})
	if len(got) != 2 || got[0].Fingerprint != "my:abc123" || got[0].Calls != 5 || got[0].TotalMS != 10 ||
		got[1].Fingerprint != "pg:1" || got[1].Calls != 4 || got[1].TotalMS != 5 {
		t.Errorf("statements %+v", got)
	}
}

// The report still validates, keeps pg:<queryid> fingerprints, and carries no raw OIDs or counter keys.
func TestStatementCounterIdentityWireContract(t *testing.T) {
	st := &observed{}
	st.statements([]dbhelper.Statement{pgStatement("16384:10:42:true", "shop", 10, 100), pgStatement("16385:10:42:true", "shop", 20, 200)})
	got := st.statements([]dbhelper.Statement{pgStatement("16384:10:42:true", "shop", 15, 150), pgStatement("16385:10:42:true", "shop", 25, 250)})

	item := ObservedInstance{ID: instID, Engine: "postgres", At: time.Now().UTC(), WindowS: 60, Statements: &got}
	body, err := json.Marshal(map[string]any{"instances": []ObservedInstance{item}})
	if err != nil {
		t.Fatal(err)
	}
	v, err := jsonschema.UnmarshalJSON(bytes.NewReader(body))
	if err != nil {
		t.Fatal(err)
	}
	if err := observedSchema(t).Validate(v); err != nil {
		t.Errorf("db.observed invalid: %v\n%s", err, body)
	}
	for _, s := range got {
		if s.Fingerprint != "pg:42" || strings.Contains(s.Fingerprint, "16384") {
			t.Errorf("fingerprint %q leaks an identity field or changed", s.Fingerprint)
		}
	}
	for _, leaked := range []string{"16384", "16385", `"dbid"`, `"userid"`, "counter_key"} {
		if bytes.Contains(body, []byte(leaked)) {
			t.Errorf("the report carries %q: %s", leaked, body)
		}
	}
}
