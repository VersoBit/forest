package dbhelper

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// sqlRunner answers psql / mysql by the SQL on their stdin.
func sqlRunner(th *testHelper, answer func(sql string) string) {
	th.run.handle = func(c Cmd) (string, error) {
		return answer(th.run.stdins[c.Name]), nil
	}
}

func TestDatabaseCreatePostgresSQLOnStdin(t *testing.T) {
	th := newTestHelper(t, Postgres)
	var sqls []string
	th.run.handle = func(c Cmd) (string, error) {
		sql := th.run.stdins[c.Name]
		sqls = append(sqls, sql)
		if strings.Contains(strings.Join(c.Args, " "), "-c") {
			t.Errorf("SQL in argv: %v", c.Args)
		}
		return "", nil // no such database yet
	}
	if err := th.DatabaseCreate(context.Background(), DatabaseOptions{Name: "app", Owner: "app"}); err != nil {
		t.Fatal(err)
	}
	if len(sqls) != 3 || sqls[1] != `CREATE DATABASE "app" ENCODING 'UTF8' TEMPLATE template0 OWNER "app";` ||
		sqls[2] != `REVOKE CONNECT, TEMPORARY ON DATABASE "app" FROM PUBLIC;` {
		t.Errorf("sql %q", sqls)
	}
	if decode(t, th.out.String())["changed"] != true {
		t.Errorf("result %s", th.out)
	}
	// An existing database never gets the PUBLIC revoke; only a fresh one does (owner convergence stays ALTER).
	th = newTestHelper(t, Postgres)
	sqls = nil
	sqlRunner(th, func(sql string) string {
		sqls = append(sqls, sql)
		if strings.HasPrefix(sql, "SELECT pg_get_userbyid") {
			return "postgres\n"
		}
		return ""
	})
	if err := th.DatabaseCreate(context.Background(), DatabaseOptions{Name: "app", Owner: "app"}); err != nil {
		t.Fatal(err)
	}
	if len(sqls) != 2 || sqls[1] != `ALTER DATABASE "app" OWNER TO "app";` {
		t.Errorf("existing database sql %q", sqls)
	}
	if err := newTestHelper(t, Postgres).DatabaseCreate(context.Background(), DatabaseOptions{Name: "a;b"}); ExitCode(err) != ExitUsage {
		t.Errorf("bad name: %v", err)
	}
	if err := newTestHelper(t, Redis).DatabaseCreate(context.Background(), DatabaseOptions{Name: "a"}); ExitCode(err) != ExitUnsupported {
		t.Errorf("redis: %v", err)
	}
}

func TestDatabaseDropMySQLWhenPresent(t *testing.T) {
	th := newTestHelper(t, MariaDB)
	sqlRunner(th, func(sql string) string {
		if strings.HasPrefix(sql, "SELECT COUNT(*)") {
			return "1\n"
		}
		return ""
	})
	if err := th.DatabaseDrop(context.Background(), "shop"); err != nil {
		t.Fatal(err)
	}
	c, _ := th.run.call("mariadb")
	if th.run.stdins["mariadb"] != "DROP DATABASE IF EXISTS `shop`;" || strings.Contains(strings.Join(c.Args, " "), "s3cr") {
		t.Errorf("last sql %q args %v", th.run.stdins["mariadb"], c.Args)
	}
}

func TestUserApplyMySQLPasswordNeverInArgv(t *testing.T) {
	th := newTestHelper(t, MySQL)
	spec := filepath.Join(th.Root, "spec.json")
	os.WriteFile(spec, []byte(`{"username":"app","password":"us'er-pw","grants":[{"database":"app","privileges":["SELECT"]}],"state":"present"}`), 0o400)
	var all []string
	th.run.handle = func(c Cmd) (string, error) {
		sql := th.run.stdins[c.Name]
		all = append(all, sql)
		if strings.Contains(strings.Join(c.Args, " "), "us'er") {
			t.Errorf("password in argv %v", c.Args)
		}
		switch {
		case strings.HasPrefix(sql, "SELECT COUNT(*)"):
			return "0\n", nil
		case strings.HasPrefix(sql, "SELECT DISTINCT TABLE_SCHEMA"):
			return "old\n", nil
		}
		return "", nil
	}
	if err := th.UserApply(context.Background(), spec); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(all, "\n")
	for _, want := range []string{
		"CREATE USER 'app'@'%' IDENTIFIED BY 'us''er-pw';",
		"REVOKE ALL PRIVILEGES ON `old`.* FROM 'app'@'%';",
		"GRANT SELECT ON `app`.* TO 'app'@'%';",
	} {
		if !strings.Contains(joined, want) {
			t.Errorf("missing %q in\n%s", want, joined)
		}
	}
	if strings.Contains(th.out.String(), "us'er") || strings.Contains(th.errOut.String(), "us'er") {
		t.Error("password in output")
	}
}

func TestUserApplyRefusesTheEngineAccounts(t *testing.T) {
	th := newTestHelper(t, Postgres)
	spec := filepath.Join(th.Root, "spec.json")
	os.WriteFile(spec, []byte(`{"username":"postgres","password":"x","state":"present"}`), 0o400)
	if err := th.UserApply(context.Background(), spec); ExitCode(err) != ExitUsage {
		t.Errorf("superuser accepted: %v", err)
	}
	os.WriteFile(spec, []byte(`{"username":"a","password":"x","extra":1}`), 0o400)
	if err := th.UserApply(context.Background(), spec); ExitCode(err) != ExitUsage {
		t.Errorf("unknown field accepted: %v", err)
	}
}

func TestPasswordSetPerEngine(t *testing.T) {
	ctx := context.Background()
	write := func(th *testHelper) string {
		f := filepath.Join(th.Root, "new")
		os.WriteFile(f, []byte("n3w-pw\n"), 0o400)
		return f
	}

	th := newTestHelper(t, Postgres)
	if err := th.PasswordSet(ctx, write(th), false); err != nil {
		t.Fatal(err)
	}
	if th.run.stdins["psql"] != `ALTER ROLE "postgres" WITH PASSWORD 'n3w-pw';` {
		t.Errorf("postgres sql %q", th.run.stdins["psql"])
	}

	th = newTestHelper(t, MySQL)
	sqlRunner(th, func(sql string) string {
		if strings.HasPrefix(sql, "SELECT Host") {
			return "%\nlocalhost\n"
		}
		return ""
	})
	if err := th.PasswordSet(ctx, write(th), false); err != nil {
		t.Fatal(err)
	}
	if got := th.run.stdins["mysql"]; got != "ALTER USER 'root'@'%' IDENTIFIED BY 'n3w-pw';\nALTER USER 'root'@'localhost' IDENTIFIED BY 'n3w-pw';\n" {
		t.Errorf("mysql sql %q", got)
	}

	th = newTestHelper(t, Valkey)
	os.MkdirAll(filepath.Join(th.Root, filepath.Dir(kvACLPath)), 0o700)
	th.run.handle = func(Cmd) (string, error) { return "OK", nil }
	if err := th.PasswordSet(ctx, write(th), false); err != nil {
		t.Fatal(err)
	}
	sum := sha256.Sum256([]byte("n3w-pw"))
	c, _ := th.run.call("valkey-cli")
	args := strings.Join(c.Args, " ")
	if !strings.Contains(args, "ACL SETUSER default resetpass #"+hex.EncodeToString(sum[:])) || strings.Contains(args, "n3w-pw") {
		t.Errorf("valkey args %q", args)
	}
	acl, _ := os.ReadFile(filepath.Join(th.Root, kvACLPath))
	if !strings.Contains(string(acl), hex.EncodeToString(sum[:])) || strings.Contains(string(acl), "n3w-pw") {
		t.Errorf("acl %q", acl)
	}
}

type pgApplyCall struct {
	db  string
	sql string
}

// pgApplyCallRunner answers psql calls and records the database and stdin SQL of each one.
func pgApplyCallRunner(th *testHelper, answer func(db, sql string) (string, error)) *[]pgApplyCall {
	var calls []pgApplyCall
	th.run.handle = func(c Cmd) (string, error) {
		sql := th.run.stdins[c.Name]
		db := ""
		for i := 0; i+1 < len(c.Args); i++ {
			if c.Args[i] == "-d" {
				db = c.Args[i+1]
			}
		}
		if c.Name == "psql" {
			calls = append(calls, pgApplyCall{db: db, sql: sql})
		}
		return answer(db, sql)
	}
	return &calls
}

func writePGApplySpec(t *testing.T, th *testHelper, spec string) string {
	t.Helper()
	p := filepath.Join(th.Root, "spec.json")
	if err := os.WriteFile(p, []byte(spec), 0o400); err != nil {
		t.Fatal(err)
	}
	return p
}

func pgApplyCallIndex(calls []pgApplyCall, pred func(pgApplyCall) bool) int {
	for i, c := range calls {
		if pred(c) {
			return i
		}
	}
	return -1
}

func assertPGApplySchemaRevokes(t *testing.T, sql string) {
	t.Helper()
	for _, want := range []string{
		"REVOKE ALL PRIVILEGES ON SCHEMA %I FROM %I",
		"REVOKE ALL PRIVILEGES ON ALL TABLES IN SCHEMA %I FROM %I",
		"REVOKE ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA %I FROM %I",
		"ALTER DEFAULT PRIVILEGES IN SCHEMA %I REVOKE ALL PRIVILEGES ON TABLES FROM %I",
		"ALTER DEFAULT PRIVILEGES IN SCHEMA %I REVOKE ALL PRIVILEGES ON SEQUENCES FROM %I",
		"o text := 'app'",
		"FOR r IN SELECT n.nspname FROM pg_namespace n WHERE " + pgUserSchemas,
	} {
		if !strings.Contains(sql, want) {
			t.Errorf("schema revoke lacks %q:\n%s", want, sql)
		}
	}
}

func TestPGUserApplyRevokesRemovedDatabaseEverywhere(t *testing.T) {
	th := newTestHelper(t, Postgres)
	spec := writePGApplySpec(t, th, `{"username":"app","password":"pw","grants":[{"database":"app","privileges":["ALL PRIVILEGES"]}],"state":"present"}`)
	calls := pgApplyCallRunner(th, func(db, sql string) (string, error) {
		switch {
		case strings.Contains(sql, "FROM pg_roles"):
			return "1\n", nil
		case strings.Contains(sql, "FROM pg_database"):
			return "app\nlegacy\ntemplate0\ntemplate1\npostgres\n", nil
		}
		return "", nil
	})
	if err := th.UserApply(context.Background(), spec); err != nil {
		t.Fatal(err)
	}
	cs := *calls
	dbRevoke := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "postgres" && c.sql == `REVOKE ALL PRIVILEGES ON DATABASE "legacy" FROM "app";`
	})
	schemaRevoke := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "legacy" && strings.HasPrefix(c.sql, "DO $forest$")
	})
	if dbRevoke < 0 || schemaRevoke < 0 {
		t.Fatalf("legacy database was not revoked entirely: %+v", cs)
	}
	if dbRevoke > schemaRevoke {
		t.Errorf("database revoked after its objects")
	}
	assertPGApplySchemaRevokes(t, cs[schemaRevoke].sql)
	for _, c := range cs {
		if strings.Contains(c.sql, "FROM pg_database") {
			continue
		}
		if c.db == "template0" || c.db == "template1" {
			t.Errorf("touched template database %s: %q", c.db, c.sql)
		}
		for _, system := range []string{"template0", "template1", "postgres"} {
			if strings.Contains(c.sql, `ON DATABASE "`+system+`"`) {
				t.Errorf("touched system database in %q", c.sql)
			}
		}
		if c.db == "postgres" && strings.HasPrefix(c.sql, "DO $forest$") {
			t.Errorf("revoked inside the postgres maintenance database")
		}
	}
	// The kept database is converged from a clean slate as well.
	revokeDB := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "postgres" && c.sql == `REVOKE ALL PRIVILEGES ON DATABASE "app" FROM "app";`
	})
	revokeSchema := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "app" && strings.Contains(c.sql, "REVOKE ALL PRIVILEGES ON SCHEMA")
	})
	grantDB := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "postgres" && c.sql == `GRANT ALL PRIVILEGES ON DATABASE "app" TO "app";`
	})
	grantSchema := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "app" && strings.Contains(c.sql, "GRANT ALL ON SCHEMA")
	})
	if revokeDB < 0 || revokeSchema < 0 || grantDB < 0 || grantSchema < 0 ||
		!(revokeDB < revokeSchema && revokeSchema < grantDB && grantDB < grantSchema) {
		t.Errorf("kept database order %d %d %d %d", revokeDB, revokeSchema, grantDB, grantSchema)
	}
	for _, want := range []string{
		"GRANT ALL ON SCHEMA %I TO %I",
		"GRANT ALL ON ALL TABLES IN SCHEMA %I TO %I",
		"ALTER DEFAULT PRIVILEGES IN SCHEMA %I GRANT ALL ON TABLES TO %I",
		"GRANT ALL ON ALL SEQUENCES IN SCHEMA %I TO %I",
		"ALTER DEFAULT PRIVILEGES IN SCHEMA %I GRANT ALL ON SEQUENCES TO %I",
	} {
		if !strings.Contains(cs[grantSchema].sql, want) {
			t.Errorf("schema grant lacks %q:\n%s", want, cs[grantSchema].sql)
		}
	}
	if strings.Contains(cs[grantSchema].sql, `GRANT "ALL"`) {
		t.Errorf("privilege quoted as an identifier:\n%s", cs[grantSchema].sql)
	}
}

func TestPGUserApplyNarrowingRevokesBeforeGranting(t *testing.T) {
	th := newTestHelper(t, Postgres)
	spec := writePGApplySpec(t, th, `{"username":"app","password":"pw","grants":[{"database":"app","privileges":["SELECT"]}],"state":"present"}`)
	calls := pgApplyCallRunner(th, func(db, sql string) (string, error) {
		if strings.Contains(sql, "FROM pg_roles") {
			return "1\n", nil
		}
		if strings.Contains(sql, "FROM pg_database") {
			return "app\n", nil
		}
		return "", nil
	})
	if err := th.UserApply(context.Background(), spec); err != nil {
		t.Fatal(err)
	}
	cs := *calls
	revokeDB := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "postgres" && c.sql == `REVOKE ALL PRIVILEGES ON DATABASE "app" FROM "app";`
	})
	revokeSchema := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "app" && strings.Contains(c.sql, "REVOKE ALL PRIVILEGES ON SCHEMA")
	})
	grantDB := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "postgres" && c.sql == `GRANT CONNECT ON DATABASE "app" TO "app";`
	})
	grantSchema := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
		return c.db == "app" && strings.Contains(c.sql, "GRANT USAGE ON SCHEMA")
	})
	if revokeDB < 0 || revokeSchema < 0 || grantDB < 0 || grantSchema < 0 {
		t.Fatalf("missing statements: %+v", cs)
	}
	if !(revokeDB < revokeSchema && revokeSchema < grantDB && grantDB < grantSchema) {
		t.Errorf("narrowing order: revoke db %d, revoke schema %d, grant db %d, grant schema %d", revokeDB, revokeSchema, grantDB, grantSchema)
	}
	assertPGApplySchemaRevokes(t, cs[revokeSchema].sql)
	for _, want := range []string{
		"GRANT USAGE ON SCHEMA %I TO %I",
		"GRANT SELECT ON ALL TABLES IN SCHEMA %I TO %I",
		"ALTER DEFAULT PRIVILEGES IN SCHEMA %I GRANT SELECT ON TABLES TO %I",
	} {
		if !strings.Contains(cs[grantSchema].sql, want) {
			t.Errorf("narrowed schema grant lacks %q:\n%s", want, cs[grantSchema].sql)
		}
	}
	for _, unwanted := range []string{"ALL SEQUENCES", "GRANT ALL PRIVILEGES"} {
		if strings.Contains(cs[grantSchema].sql, unwanted) {
			t.Errorf("narrowed grant kept %q:\n%s", unwanted, cs[grantSchema].sql)
		}
	}
}

func TestPGUserApplySplitsDatabasePrivilegesFromTablePrivileges(t *testing.T) {
	for _, tc := range []struct {
		name        string
		privileges  string
		wantDBGrant string
		wantSchema  bool
		tablePrivs  string
	}{
		{"connect", `["CONNECT"]`, `GRANT CONNECT ON DATABASE "app" TO "app";`, false, ""},
		{"create", `["CREATE"]`, `GRANT CONNECT, CREATE ON DATABASE "app" TO "app";`, false, ""},
		{"temporary", `["TEMPORARY"]`, `GRANT CONNECT, TEMPORARY ON DATABASE "app" TO "app";`, false, ""},
		{"create and temporary", `["CREATE","TEMPORARY"]`, `GRANT CONNECT, CREATE, TEMPORARY ON DATABASE "app" TO "app";`, false, ""},
		{"select", `["SELECT"]`, `GRANT CONNECT ON DATABASE "app" TO "app";`, true, "SELECT"},
		{"select and insert", `["INSERT","SELECT"]`, `GRANT CONNECT ON DATABASE "app" TO "app";`, true, "INSERT, SELECT"},
		{"connect and select", `["CONNECT","SELECT"]`, `GRANT CONNECT ON DATABASE "app" TO "app";`, true, "SELECT"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			th := newTestHelper(t, Postgres)
			spec := writePGApplySpec(t, th, `{"username":"app","password":"pw","grants":[{"database":"app","privileges":`+tc.privileges+`}],"state":"present"}`)
			calls := pgApplyCallRunner(th, func(db, sql string) (string, error) {
				if strings.Contains(sql, "FROM pg_roles") {
					return "1\n", nil
				}
				if strings.Contains(sql, "FROM pg_database") {
					return "app\n", nil
				}
				return "", nil
			})
			if err := th.UserApply(context.Background(), spec); err != nil {
				t.Fatal(err)
			}
			cs := *calls
			grant := pgApplyCallIndex(cs, func(c pgApplyCall) bool { return c.db == "postgres" && c.sql == tc.wantDBGrant })
			if grant < 0 {
				t.Fatalf("missing %q in %+v", tc.wantDBGrant, cs)
			}
			schemaGrant := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
				return c.db == "app" && strings.Contains(c.sql, "GRANT USAGE ON SCHEMA")
			})
			if tc.wantSchema != (schemaGrant >= 0) {
				t.Fatalf("schema grant present=%v, want %v: %+v", schemaGrant >= 0, tc.wantSchema, cs)
			}
			if tc.wantSchema {
				if !strings.Contains(cs[schemaGrant].sql, "GRANT "+tc.tablePrivs+" ON ALL TABLES IN SCHEMA") ||
					!strings.Contains(cs[schemaGrant].sql, "GRANT "+tc.tablePrivs+" ON TABLES") {
					t.Errorf("table grant lacks %q:\n%s", tc.tablePrivs, cs[schemaGrant].sql)
				}
				for _, dbPriv := range []string{"CONNECT", "CREATE", "TEMPORARY"} {
					if strings.Contains(cs[schemaGrant].sql, dbPriv+" ON ALL TABLES") {
						t.Errorf("database privilege %s granted on tables:\n%s", dbPriv, cs[schemaGrant].sql)
					}
				}
			}
			revokeSchema := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
				return c.db == "app" && strings.Contains(c.sql, "REVOKE ALL PRIVILEGES ON SCHEMA")
			})
			if revokeSchema < 0 || revokeSchema > grant {
				t.Errorf("prior grants not revoked before granting: %+v", cs)
			}
		})
	}
}

func TestPGUserApplyAllPrivilegesAndEmptyGrants(t *testing.T) {
	t.Run("ALL PRIVILEGES and empty privilege list grant the full set after revoking", func(t *testing.T) {
		for _, privs := range []string{`["ALL PRIVILEGES"]`, `[]`} {
			th := newTestHelper(t, Postgres)
			spec := writePGApplySpec(t, th, `{"username":"app","password":"pw","grants":[{"database":"app","privileges":`+privs+`}],"state":"present"}`)
			calls := pgApplyCallRunner(th, func(db, sql string) (string, error) {
				if strings.Contains(sql, "FROM pg_roles") {
					return "1\n", nil
				}
				if strings.Contains(sql, "FROM pg_database") {
					return "app\n", nil
				}
				return "", nil
			})
			if err := th.UserApply(context.Background(), spec); err != nil {
				t.Fatal(err)
			}
			cs := *calls
			grantDB := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
				return c.db == "postgres" && c.sql == `GRANT ALL PRIVILEGES ON DATABASE "app" TO "app";`
			})
			grantSchema := pgApplyCallIndex(cs, func(c pgApplyCall) bool {
				return c.db == "app" && strings.Contains(c.sql, "GRANT ALL ON SCHEMA")
			})
			if grantDB < 0 || grantSchema < 0 {
				t.Fatalf("privileges %s: missing all-privileges grants: %+v", privs, cs)
			}
			if strings.Contains(cs[grantSchema].sql, `GRANT "ALL"`) {
				t.Errorf("privilege quoted as an identifier:\n%s", cs[grantSchema].sql)
			}
			assertPGApplySchemaRevokes(t, cs[pgApplyCallIndex(cs, func(c pgApplyCall) bool {
				return c.db == "app" && strings.Contains(c.sql, "REVOKE ALL PRIVILEGES ON SCHEMA")
			})].sql)
		}
	})

	t.Run("empty desired grants revoke every database", func(t *testing.T) {
		th := newTestHelper(t, Postgres)
		spec := writePGApplySpec(t, th, `{"username":"app","password":"pw","grants":[],"state":"present"}`)
		calls := pgApplyCallRunner(th, func(db, sql string) (string, error) {
			if strings.Contains(sql, "FROM pg_roles") {
				return "1\n", nil
			}
			if strings.Contains(sql, "FROM pg_database") {
				return "app\nlegacy\n", nil
			}
			return "", nil
		})
		if err := th.UserApply(context.Background(), spec); err != nil {
			t.Fatal(err)
		}
		cs := *calls
		for _, d := range []string{"app", "legacy"} {
			if pgApplyCallIndex(cs, func(c pgApplyCall) bool {
				return c.db == "postgres" && c.sql == `REVOKE ALL PRIVILEGES ON DATABASE "`+d+`" FROM "app";`
			}) < 0 {
				t.Errorf("database %s not revoked: %+v", d, cs)
			}
			if pgApplyCallIndex(cs, func(c pgApplyCall) bool {
				return c.db == d && strings.HasPrefix(c.sql, "DO $forest$")
			}) < 0 {
				t.Errorf("database %s objects not revoked: %+v", d, cs)
			}
		}
		for _, c := range cs {
			if strings.HasPrefix(strings.TrimSpace(c.sql), "GRANT ") || strings.Contains(c.sql, "GRANT ALL ON SCHEMA") {
				t.Errorf("grant issued for empty desired grants: %q", c.sql)
			}
		}
		if decode(t, th.out.String())["changed"] != true {
			t.Errorf("result %s", th.out)
		}
	})
}
