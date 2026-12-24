//go:build e2e

package e2e

import (
	"context"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"
	"time"

	"mailportage/internal/vault"

	"github.com/jackc/pgx/v5"
	nacl "golang.org/x/crypto/nacl/box"
)

const dbName = "mp-lab-db"

type platform struct {
	t                 *testing.T
	admin, app, owner *pgx.Conn
	masterPub         [32]byte
	keyFile, caFile   string
	runner            string
	runnerLogs        strings.Builder
}

func connect(t *testing.T, role string) *pgx.Conn {
	t.Helper()
	var err error
	for range 60 {
		var c *pgx.Conn
		if c, err = pgx.Connect(bg, fmt.Sprintf("postgres://mp_%s:%s@%s/mailportage", role, role, dbName)); err == nil {
			t.Cleanup(func() { c.Close(bg) })
			return c
		}
		time.Sleep(500 * time.Millisecond)
	}
	t.Fatal(err)
	return nil
}

// newPlatform starts a database with the real schema and roles.
func newPlatform(t *testing.T) *platform {
	t.Helper()
	sh("rm", "-f", "-v", dbName)
	must("create", "--name", dbName, "--label", "mp.lab=1", "--network", labNet, "-e", "POSTGRES_PASSWORD=x", "-e", "POSTGRES_DB=mailportage",
		"-e", "MP_DB_APP_PASSWORD=app", "-e", "MP_DB_ADMIN_PASSWORD=admin", "-e", "MP_DB_RUNNER_PASSWORD=runner", "-e", "MP_DB_OWNER_PASSWORD=owner", "postgres:18-alpine")
	must("cp", "/src/docker/postgres/10-roles.sh", dbName+":/docker-entrypoint-initdb.d/10-roles.sh")
	must("start", dbName)
	t.Cleanup(func() { sh("rm", "-f", "-v", dbName) })
	p := &platform{t: t, owner: connect(t, "owner")}
	schema, err := os.ReadFile("/src/database/schema.sql")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := p.owner.PgConn().Exec(bg, string(schema)).ReadAll(); err != nil {
		t.Fatal(err)
	}
	p.admin, p.app = connect(t, "admin"), connect(t, "app")
	pub, priv, _ := vault.Generate()
	b, _ := base64.StdEncoding.DecodeString(pub)
	copy(p.masterPub[:], b)
	dir := t.TempDir()
	p.keyFile, p.caFile = dir+"/key", dir+"/ca"
	os.WriteFile(p.keyFile, []byte(priv), 0o644)
	os.WriteFile(p.caFile, caPEM, 0o644)
	return p
}

func (p *platform) exec(c *pgx.Conn, sql string, a ...any) {
	p.t.Helper()
	if _, err := c.Exec(bg, sql, a...); err != nil {
		p.t.Fatalf("%.80s: %v", sql, err)
	}
}

func (p *platform) str(sql string, a ...any) string {
	p.t.Helper()
	var s *string
	if err := p.owner.QueryRow(bg, sql, a...).Scan(&s); err != nil {
		p.t.Fatalf("%.80s: %v", sql, err)
	}
	if s == nil {
		return ""
	}
	return *s
}

type tenant struct {
	p        *platform
	id       string
	pub      *[32]byte
	transfer string
	dest     string
}

func (p *platform) tenant(name, profile string) *tenant {
	pub, priv, _ := nacl.GenerateKey(rand.Reader)
	wrapped, _ := nacl.SealAnonymous(nil, priv[:], &p.masterPub, rand.Reader)
	x := &tenant{p: p, pub: pub}
	if err := p.admin.QueryRow(bg, `INSERT INTO tenants (name, public_key, wrapped_private_key, trusted) VALUES ($1, $2, $3, true) RETURNING id`, name, pub[:], wrapped).Scan(&x.id); err != nil {
		p.t.Fatal(err)
	}
	x.enter()
	if err := p.app.QueryRow(bg, `INSERT INTO transfers (tenant_id, name, source_profile, source_host, source_port, dest_profile, dest_host, dest_port, attested_at)
VALUES ($1, 'x', $2, $3, 993, 'imap', $4, 993, now()) RETURNING id`, x.id, profile, srcHost, dovHost).Scan(&x.transfer); err != nil {
		p.t.Fatal(err)
	}
	p.exec(p.app, `SELECT request_launch($1)`, x.transfer)
	return x
}

func (x *tenant) enter() { x.p.exec(x.p.app, `SELECT set_config('app.tenant_id', $1, false)`, x.id) }

func (x *tenant) mailbox(src, dst, srcPass string) string {
	x.enter()
	var id string
	if err := x.p.app.QueryRow(bg, `INSERT INTO mailboxes (tenant_id, transfer_id, source_user, dest_user) VALUES ($1, $2, $3, $4) RETURNING id`, x.id, x.transfer, src, dst).Scan(&id); err != nil {
		x.p.t.Fatal(err)
	}
	x.seal(id, src, dst, srcPass)
	return id
}

func (x *tenant) seal(id, src, dst, srcPass string) {
	host := x.dest
	if host == "" {
		host = dovHost
	}
	for _, s := range [][4]string{{"source", srcHost, src, srcPass}, {"dest", host, dst, pass}} {
		m, _ := json.Marshal(map[string]any{"v": 1, "mailbox": id, "side": s[0], "host": s[1], "user": s[2], "password": base64.StdEncoding.EncodeToString([]byte(s[3]))})
		sealed, _ := nacl.SealAnonymous(nil, m, x.pub, rand.Reader)
		x.p.exec(x.p.app, `INSERT INTO secrets (mailbox_id, tenant_id, side, sealed) VALUES ($1, $2, $3, $4)`, id, x.id, s[0], sealed)
	}
}

func (x *tenant) sync(mailbox string) {
	x.enter()
	x.p.exec(x.p.app, `INSERT INTO runs (tenant_id, mailbox_id, kind) VALUES ($1, $2, 'sync')`, x.id, mailbox)
}

func (p *platform) start(env ...string) {
	p.t.Helper()
	p.runner = "mp-lab-runner"
	sh("rm", "-f", p.runner)
	must("create", "--name", p.runner, "--label", "mp.lab=1", "--network", labNet, "-v", "/var/run/docker.sock:/var/run/docker.sock",
		"-e", "MP_DATABASE_URL=postgres://mp_runner:runner@"+dbName+"/mailportage", "-e", "MP_MASTER_KEY_FILE=/key", "-e", "MP_EXTRA_CA_FILE=/ca",
		"-e", "MP_ALLOW_CIDR="+eng.AllowCIDR[0], "-e", "MP_EGRESS_NETWORK="+labNet, "-e", strings.Join(append(env, "X=1")[:1], ""), "mp-runner:dev", "serve")
	must("cp", p.keyFile, p.runner+":/key")
	must("cp", p.caFile, p.runner+":/ca")
	must("start", p.runner)
	p.t.Cleanup(func() { sh("rm", "-f", p.runner); eng.Cleanup(context.Background()) })
}

func (p *platform) kill() {
	o, _ := sh("logs", p.runner)
	p.runnerLogs.WriteString(o)
	must("kill", "-s", "KILL", p.runner)
}

func (p *platform) wait(what, sql string, a ...any) {
	p.t.Helper()
	for range 400 {
		var ok *bool
		if err := p.owner.QueryRow(bg, sql, a...).Scan(&ok); err != nil {
			p.t.Fatal(err)
		}
		if ok != nil && *ok {
			return
		}
		time.Sleep(300 * time.Millisecond)
	}
	o, _ := sh("logs", "--tail", "30", p.runner)
	p.t.Fatalf("timeout: %s\n%s\nstates: %s", what, o, p.str(`SELECT string_agg(source_user || ' ' || state || ' ' || coalesce(reason, ''), ', ') FROM mailboxes`))
}

const idle = `SELECT NOT EXISTS (SELECT 1 FROM runs WHERE state = 'running' OR (state = 'queued' AND not_before <= now()))`

// Required tests 5 (execution), 7, 9 and 10 with two customers at the same time.
func TestServiceTwoTenants(t *testing.T) {
	p := newPlatform(t)
	p.exec(p.admin, `UPDATE settings SET max_running = 2`)
	a, b := p.tenant("A", "imap"), p.tenant("B", "imap")
	for i := range 6 {
		u := fmt.Sprintf("big%d", i)
		open(t, srcHost, u+"@source.test").fill("INBOX", u+"-", 5, 2000)
		a.sync(a.mailbox(u+"@source.test", u+"@dovecot.test", pass))
	}
	bad := a.mailbox("bad@source.test", "bad@dovecot.test", "wrong-secret-value")
	a.sync(bad)
	// A hostile address is only ever an address.
	open(t, srcHost, "--delete2@source.test").fill("INBOX", "h", 2, 100)
	open(t, dovHost, "--expunge1@dovecot.test").fill("INBOX", "kept", 1, 100)
	a.sync(a.mailbox("--delete2@source.test", "--expunge1@dovecot.test", pass))
	open(t, srcHost, "small@source.test").fill("INBOX", "small-", 3, 2000)
	small := b.mailbox("small@source.test", "small@dovecot.test", pass)
	b.sync(small)
	p.start()
	p.wait("all runs", idle)

	if n := p.str(`SELECT count(*)::text FROM mailboxes WHERE state = 'success'`); n != "8" {
		t.Errorf("%s successes: %s", n, p.str(`SELECT string_agg(source_user || ' ' || state || ' ' || coalesce(reason, ''), ', ') FROM mailboxes`))
	}
	if s := p.str(`SELECT state || ' ' || reason FROM mailboxes WHERE id = $1`, bad); s != "failed source_auth" {
		t.Error(s)
	}
	if s := p.str(`SELECT string_agg((account = account_key('source', $1, 'bad@source.test'))::text, ',') FROM auth_failures`, srcHost); s != "true" {
		t.Errorf("refused password not counted: %q", s)
	}
	if n := p.str(`SELECT count(*)::text FROM runs WHERE mailbox_id = $1`, bad); n != "1" {
		t.Errorf("a refused password was tried %s times", n)
	}
	// B joined after eight runs of A and must not wait for them.
	if n := p.str(`SELECT count(*)::text FROM runs WHERE started_at < (SELECT started_at FROM runs WHERE mailbox_id = $1)`, small); n > "1" {
		t.Errorf("%s runs of the big customer went first", n)
	}
	if n := p.str(`SELECT count(*)::text FROM runs WHERE tenant_id = $1 AND (log LIKE '%small%' OR report::text LIKE '%small%')`, a.id); n != "0" {
		t.Error("data of B in the logs of A")
	}
	if n := p.str(`SELECT count(*)::text FROM runs WHERE mailbox_id = $1 AND log LIKE '%small@source.test%'`, small); n != "1" {
		t.Error("the log of B is missing")
	}
	got := open(t, dovHost, "--expunge1@dovecot.test").marks("INBOX")
	exact(t, got, 3)
	exact(t, open(t, dovHost, "big3@dovecot.test").marks("INBOX"), 5)

	dump := must("exec", dbName, "pg_dump", "-U", "postgres", "mailportage")
	logs, _ := sh("logs", p.runner)
	inspect := must("inspect", p.runner)
	if !strings.Contains(dump, "big3@source.test") || !strings.Contains(logs, "run finished") {
		t.Fatal("nothing to look at")
	}
	for _, s := range []string{`s#$H`, "wrong-secret-value", base64.StdEncoding.EncodeToString([]byte(pass))} {
		if strings.Contains(dump+logs+inspect, s) {
			t.Error("password found in the database, the logs or the settings")
		}
	}
}

// The copy service is killed without warning, twice, in the middle of copies.
func TestServiceSurvivesCrash(t *testing.T) {
	p := newPlatform(t)
	a := p.tenant("A", "imap")
	for _, u := range []string{"crash1", "crash2"} {
		open(t, srcHost, u+"@source.test").fill("INBOX", u+"-", 250, 40_000)
		a.sync(a.mailbox(u+"@source.test", u+"@dovecot.test", pass))
	}
	for range 2 {
		p.start()
		p.wait("a copy in progress", `SELECT count(*) = 2 FROM runs WHERE state = 'running' AND (progress->>'copied')::int > 0`)
		p.kill()
		if left, _ := sh("ps", "-q", "--filter", "label=mp.role=job"); left == "" {
			t.Log("the job containers were already gone")
		}
	}
	p.start()
	p.wait("the end", `SELECT count(*) = 2 FROM mailboxes WHERE state = 'success'`)
	for _, u := range []string{"crash1", "crash2"} {
		exact(t, open(t, dovHost, u+"@dovecot.test").marks("INBOX"), 250)
	}
	if n := p.str(`SELECT count(*)::text FROM runs WHERE reason = 'interrupted' AND state = 'done'`); n < "2" {
		t.Errorf("%s interrupted runs recorded", n)
	}
	time.Sleep(2 * time.Second)
	if left, _ := sh("ps", "-aq", "--filter", "label=mp.role"); left != "" {
		t.Error("containers left behind")
	}
}

func TestServiceStopLimitsAndMovedServer(t *testing.T) {
	p := newPlatform(t)
	a := p.tenant("A", "google")
	open(t, srcHost, "stop@source.test").fill("INBOX", "s", 300, 40_000)
	stop := a.mailbox("stop@source.test", "stop@dovecot.test", pass)
	limited := a.mailbox("limited@source.test", "limited@dovecot.test", pass)
	moved := a.mailbox("moved@source.test", "moved@dovecot.test", pass)
	a.sync(stop)
	p.start()
	p.wait("copy started", `SELECT (progress->>'copied')::int > 0 FROM runs WHERE mailbox_id = $1`, stop)
	a.enter()
	p.exec(p.app, `UPDATE runs SET stop_requested = true WHERE mailbox_id = $1`, stop)
	p.wait("stopped", `SELECT state = 'stopped' FROM mailboxes WHERE id = $1`, stop)

	// The password was given for the first address: it must not follow the change.
	a.enter()
	p.exec(p.app, `UPDATE mailboxes SET source_user = 'someone-else@source.test' WHERE id = $1`, moved)
	a.sync(moved)
	p.wait("moved", `SELECT state = 'failed' AND reason = 'passwords_outdated' FROM mailboxes WHERE id = $1`, moved)

	// Everything read so far counts against the daily limit of that account only.
	if n := p.str(`SELECT count(*)::text FROM account_usage`); n != "1" {
		t.Errorf("%s usage records", n)
	}
	p.exec(p.owner, `UPDATE account_usage SET bytes = 2000000000`)
	a.sync(stop)
	p.wait("paused", `SELECT state = 'paused_quota' FROM mailboxes WHERE id = $1`, stop)
	if s := p.str(`SELECT (not_before BETWEEN now() + interval '23 hours' AND now() + interval '25 hours')::text FROM runs WHERE mailbox_id = $1 AND state = 'queued'`, stop); s != "true" {
		t.Error("the pause is not resumed the next day")
	}
	a.sync(limited)
	p.wait("other account not limited", `SELECT state = 'success' FROM mailboxes WHERE id = $1`, limited)
}

// A large customer: more instances than Docker has networks by default, on one
// pair of servers, with the big mailbox first and within the memory budget.
func TestServiceManyInstances(t *testing.T) {
	const n = 32
	p := newPlatform(t)
	a := p.tenant("Large", "imap")
	p.exec(p.admin, `UPDATE settings SET max_running = $1, max_memory_mb = 100000`, n)
	p.exec(p.admin, `UPDATE tenants SET max_running = $1`, n)
	p.exec(p.admin, `INSERT INTO host_limits VALUES ($1, 100), ($2, 100)`, srcHost, dovHost)
	var last string
	for i := range n {
		u := fmt.Sprintf("many%d", i)
		open(t, srcHost, u+"@source.test").fill("INBOX", u+"-", 60, 2000)
		last = a.mailbox(u+"@source.test", u+"@dovecot.test", pass)
		a.sync(last)
	}
	p.exec(p.owner, `UPDATE runs SET bytes = 999 WHERE mailbox_id = $1`, last)
	p.start()
	peak := 0
	for range 300 {
		var now, left int
		if err := p.owner.QueryRow(bg, `SELECT count(*) FILTER (WHERE state = 'running'), count(*) FILTER (WHERE state <> 'done') FROM runs`).Scan(&now, &left); err != nil {
			t.Fatal(err)
		}
		if peak = max(peak, now); left == 0 {
			break
		}
		time.Sleep(300 * time.Millisecond)
	}
	t.Logf("%d copies at the same time, %s seconds", peak, p.str(`SELECT round(extract(epoch FROM max(finished_at) - min(started_at)))::text FROM runs`))
	if peak < n-4 {
		t.Errorf("only %d copies at the same time", peak)
	}
	if s := p.str(`SELECT count(*)::text FROM mailboxes WHERE state = 'success' AND messages = 60 AND memory_mb = 384`); s != fmt.Sprint(n) {
		t.Errorf("%s successes: %s", s, p.str(`SELECT string_agg(DISTINCT state || ' ' || coalesce(reason, ''), ', ') FROM mailboxes`))
	}
	if s := p.str(`SELECT (mailbox_id = $1)::text FROM runs ORDER BY started_at LIMIT 1`, last); s != "true" {
		t.Error("the largest mailbox must start first")
	}

	// With a budget for three copies, a fourth one waits.
	p.exec(p.admin, `UPDATE settings SET max_memory_mb = 1200, tenant_memory_percent = 100`)
	for id := range strings.SplitSeq(p.str(`SELECT string_agg(id::text, ',') FROM mailboxes`), ",") {
		a.sync(id)
	}
	peak = 0
	for range 40 {
		var now int
		p.owner.QueryRow(bg, `SELECT count(*) FROM runs WHERE state = 'running'`).Scan(&now)
		peak = max(peak, now)
		time.Sleep(250 * time.Millisecond)
	}
	if peak != 3 {
		t.Errorf("%d copies with memory for 3", peak)
	}
}

// Microsoft 365 through the queue, a mailbox without enough room, and a
// password corrected after the launch.
func TestServiceMicrosoftQuotaAndCorrection(t *testing.T) {
	microsoft(t, 600)
	p := newPlatform(t)
	cloudBox := open(t, srcHost, "cloud@source.test")
	cloudBox.fill("INBOX", "ms", 4, 2000)
	a := p.tenant("A", "microsoft")
	a.enter()
	box := a.mailbox("cloud@source.test", "fromcloud@dovecot.test", pass)
	p.exec(p.app, `DELETE FROM secrets WHERE side = 'source'`)
	if _, err := p.app.Exec(bg, `INSERT INTO runs (tenant_id, mailbox_id, kind) VALUES ($1, $2, 'sync')`, a.id, box); err == nil || !strings.Contains(err.Error(), "microsoft_access_missing") {
		t.Fatal(err)
	}
	m, _ := json.Marshal(map[string]any{"v": 1, "mailbox": a.transfer, "side": "source", "host": directory, "user": directory, "password": base64.StdEncoding.EncodeToString([]byte("lab-client-secret"))})
	sealed, _ := nacl.SealAnonymous(nil, m, a.pub, rand.Reader)
	p.exec(p.app, `INSERT INTO microsoft_apps (transfer_id, tenant_id, side, directory_id, client_id, sealed) VALUES ($1, $2, 'source', $3, $3, $4)`, a.transfer, a.id, directory, sealed)
	a.sync(box)

	b := p.tenant("B", "imap")
	wrong := b.mailbox("fix@source.test", "fix@dovecot.test", "old-password")
	open(t, srcHost, "fix@source.test").fill("INBOX", "f", 3, 200)
	open(t, srcHost, "fix@source.test").fill("Sent", "g", 2, 200)
	b.sync(wrong)
	p.start("MP_MICROSOFT_AUTHORITY=http://mp-lab-ms")
	p.wait("Microsoft copy", `SELECT state = 'success' FROM mailboxes WHERE id = $1`, box)
	exact(t, open(t, dovHost, "fromcloud@dovecot.test").marks("INBOX"), cloudBox.count("INBOX"))

	p.wait("refused", `SELECT state = 'failed' AND reason = 'source_auth' FROM mailboxes WHERE id = $1`, wrong)
	b.enter()
	p.exec(p.app, `DELETE FROM secrets WHERE mailbox_id = $1`, wrong)
	b.seal(wrong, "fix@source.test", "fix@dovecot.test", pass)
	b.sync(wrong)
	p.wait("corrected", `SELECT state = 'success' FROM mailboxes WHERE id = $1`, wrong)
	exact(t, open(t, dovHost, "fix@dovecot.test").marks("INBOX"), 3)
	// The report compares each folder with the one it was copied to.
	if n := p.str(`SELECT string_agg(f.key || ' ' || (f.value->>'messages') || ' ' || coalesce(report->'dest_folders'->(report->'to'->>f.key)->>'messages', 'none'), ', ' ORDER BY f.key)
		FROM runs, jsonb_each(report->'source_folders') f WHERE mailbox_id = $1 AND status = 'success' AND (f.value->>'messages')::int > 0`, wrong); n != "INBOX 3 3, Sent 2 2" {
		t.Errorf("folders of the report: %s", n)
	}

	// The throwaway SmarterMail gives 1000 MB to each mailbox.
	open(t, smHost, "u6@smarter.test")
	open(t, srcHost, "roomy@source.test").fill("INBOX", "q", 3, 1000)
	c := p.tenant("C", "imap")
	c.enter()
	p.exec(p.app, `UPDATE transfers SET dest_host = $1 WHERE id = $2`, smHost, c.transfer)
	c.dest = smHost
	fits := c.mailbox("roomy@source.test", "u6@smarter.test", pass)
	p.exec(p.app, `INSERT INTO runs (tenant_id, mailbox_id, kind) VALUES ($1, $2, 'check')`, c.id, fits)
	p.wait("check", `SELECT state = 'ready' FROM mailboxes WHERE id = $1`, fits)
	if n := p.str(`SELECT (report->>'quota_max_kb')::text FROM runs WHERE mailbox_id = $1`, fits); n != "1024000" {
		t.Errorf("quota %s", n)
	}
	if n := p.str(`SELECT messages::text FROM mailboxes WHERE id = $1`, fits); n != "3" {
		t.Errorf("%s messages counted by the check", n)
	}
}

// What the administration pages do: stop everything, hold, suspend, resume.
func TestServiceEmergencyStopAndSuspension(t *testing.T) {
	p := newPlatform(t)
	a, b := p.tenant("A", "imap"), p.tenant("B", "imap")
	boxes := map[*tenant]string{}
	for i, x := range []*tenant{a, b} {
		u := fmt.Sprintf("halt%d", i)
		open(t, srcHost, u+"@source.test").fill("INBOX", u+"-", 250, 40_000)
		boxes[x] = x.mailbox(u+"@source.test", u+"@dovecot.test", pass)
		x.sync(boxes[x])
	}
	p.start()
	p.wait("two copies", `SELECT count(*) = 2 FROM runs WHERE state = 'running' AND (progress->>'copied')::int > 0`)
	p.exec(p.admin, `UPDATE settings SET paused = true`)
	p.exec(p.admin, `UPDATE runs SET stop_requested = true WHERE state <> 'done'`)
	p.wait("everything stopped", `SELECT count(*) = 2 FROM mailboxes WHERE state = 'stopped'`)
	a.sync(boxes[a])
	b.sync(boxes[b])
	time.Sleep(6 * time.Second)
	if n := p.str(`SELECT count(*)::text FROM runs WHERE state = 'running'`); n != "0" {
		t.Errorf("%s copies started while the service was on hold", n)
	}
	p.exec(p.admin, `UPDATE tenants SET status = 'suspended' WHERE id = $1`, b.id)
	p.exec(p.admin, `UPDATE settings SET paused = false`)
	p.wait("the copy of A", `SELECT state = 'success' FROM mailboxes WHERE id = $1`, boxes[a])
	if s := p.str(`SELECT state FROM mailboxes WHERE id = $1`, boxes[b]); s != "queued" {
		t.Errorf("the copy of a suspended customer is %s", s)
	}
	p.exec(p.admin, `UPDATE tenants SET status = 'active' WHERE id = $1`, b.id)
	p.wait("the copy of B", `SELECT state = 'success' FROM mailboxes WHERE id = $1`, boxes[b])
	exact(t, open(t, dovHost, "halt1@dovecot.test").marks("INBOX"), 250)
}
