//go:build e2e

package e2e

import (
	"crypto/rand"
	"crypto/tls"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"strings"
	"testing"

	nacl "golang.org/x/crypto/nacl/box"
)

func (x *tenant) sealFor(owner, side, host, user, password string) []byte {
	m, _ := json.Marshal(map[string]any{"v": 1, "mailbox": owner, "side": side, "host": host, "user": user, "password": base64.StdEncoding.EncodeToString([]byte(password))})
	sealed, _ := nacl.SealAnonymous(nil, m, x.pub, rand.Reader)
	return sealed
}

// box stores an account whose destination password may be empty.
func (x *tenant) box(source, dest, destPassword string) string {
	x.enter()
	var id string
	if err := x.p.app.QueryRow(bg, `INSERT INTO mailboxes (tenant_id, transfer_id, source_user, dest_user) VALUES ($1, $2, $3, $4) RETURNING id`, x.id, x.transfer, source, dest).Scan(&id); err != nil {
		x.p.t.Fatal(err)
	}
	const put = `INSERT INTO secrets (mailbox_id, tenant_id, side, sealed) VALUES ($1, $2, $3, $4)`
	x.p.exec(x.p.app, put, id, x.id, "source", x.sealFor(id, "source", srcHost, source, pass))
	if destPassword != "" {
		x.p.exec(x.p.app, put, id, x.id, "dest", x.sealFor(id, "dest", x.dest, dest, destPassword))
	}
	return id
}

func (x *tenant) admin(password string) { x.adminAt(x.dest, password) }

func (x *tenant) adminAt(host, password string) {
	x.enter()
	const user = "postmaster@second.test"
	x.p.exec(x.p.app, `DELETE FROM dest_admins WHERE transfer_id = $1`, x.transfer)
	x.p.exec(x.p.app, `INSERT INTO dest_admins (transfer_id, tenant_id, host, admin_user, sealed) VALUES ($1, $2, $3, $4, $5)`,
		x.transfer, x.id, host, user, x.sealFor(x.transfer, "admin", host, user, password))
}

// task returns the reason of the end, empty for a success.
func (x *tenant) task(kind string, key []byte) (id, reason string) {
	x.enter()
	if err := x.p.app.QueryRow(bg, `INSERT INTO tasks (tenant_id, transfer_id, kind, public_key) VALUES ($1, $2, $3, $4) RETURNING id`, x.id, x.transfer, kind, key).Scan(&id); err != nil {
		x.p.t.Fatal(kind, err)
	}
	x.p.wait(kind, `SELECT state = 'done' FROM tasks WHERE id = $1`, id)
	return id, x.p.str(`SELECT reason FROM tasks WHERE id = $1`, id)
}

func opens(t *testing.T, user, password string) bool {
	t.Helper()
	c, err := tls.Dial("tcp", sm2Host+":993", &tls.Config{RootCAs: caPool})
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close()
	fmt.Fprintf(c, "a LOGIN \"%s\" \"%s\"\r\nb LOGOUT\r\n", user, password)
	b, _ := io.ReadAll(c)
	return strings.Contains(string(b), "a OK")
}

// Missing mailboxes are created with the administrator of the domain; the ones
// that exist are left exactly as they are.
func TestCreateMissingMailboxes(t *testing.T) {
	m := smarter{"mp-lab-sm2", sm2Host, "second.test"}
	t.Cleanup(func() { sh("rm", "-f", "-v", m.name, m.name+"-tls") })
	tok, err := m.start(labDir)
	if err != nil {
		t.Fatal(err)
	}
	for _, u := range [][2]string{{"Keep", "Kept-by-owner-1"}, {"halfway", "Chosen-Before-Crash-2"}} {
		if err := m.add(tok, u[0], u[1]); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := m.api("settings/domain/alias-put", tok, map[string]any{"alias": map[string]any{"name": "sales", "displayName": "s", "aliasTargetList": []string{"keep@second.test"}}}); err != nil {
		t.Fatal(err)
	}

	p := newPlatform(t)
	a := p.tenant("A", "imap")
	a.dest = sm2Host
	p.exec(p.owner, `UPDATE transfers SET dest_profile = 'smartermail', dest_host = $1 WHERE id = $2`, sm2Host, a.transfer)
	a.enter()
	p.exec(p.app, `SELECT request_launch($1)`, a.transfer)
	open(t, srcHost, "new1@source.test").fill("INBOX", "n", 3, 500)
	first := a.box("new1@source.test", "new1@second.test", "")
	a.box("new2@source.test", "New2@second.test", "")
	own := a.box("own@source.test", "own@second.test", "Given-By-Customer-3")
	weak := a.box("weak@source.test", "weak@second.test", "abc")
	sales := a.box("sales@source.test", "sales@second.test", "")
	keep := a.box("keep@source.test", "keep@second.test", "")
	other := a.box("other@source.test", "other@elsewhere.test", "")
	half := a.box("halfway@source.test", "halfway@second.test", "")

	state := func(id string) string {
		return p.str(`SELECT concat_ws(' ', coalesce(presence, '-'), state, reason) FROM mailboxes WHERE id = $1`, id)
	}
	p.start()
	a.admin("not the password")
	if _, why := a.task("compare", nil); why != "admin_refused" {
		t.Errorf("wrong password: %q", why)
	}
	if n := p.str(`SELECT (SELECT count(*) FROM auth_failures)::text || (SELECT count(*) FROM dest_admins)::text`); n != "10" {
		t.Errorf("refusals counted, access kept: %s", n)
	}

	a.admin(smAdmin)
	if _, why := a.task("compare", nil); why != "" {
		t.Fatalf("compare: %q", why)
	}
	for id, want := range map[string]string{first: "absent draft", own: "absent draft", sales: "absent draft", keep: "present draft", half: "present draft", other: "- draft"} {
		if s := state(id); s != want {
			t.Errorf("compared: %s, want %s", s, want)
		}
	}

	// As if the service had died just after this creation, before writing it down.
	p.exec(p.owner, `UPDATE mailboxes SET presence = 'absent' WHERE id = $1`, half)
	p.exec(p.owner, `INSERT INTO secrets (mailbox_id, tenant_id, side, sealed, generated) VALUES ($1, $2, 'dest', $3, true)`, half, a.id,
		a.sealFor(half, "dest", sm2Host, "halfway@second.test", "Chosen-Before-Crash-2"))
	if _, why := a.task("create", nil); why != "" {
		t.Fatalf("create: %q", why)
	}
	p.wait("tests of the new mailboxes", idle)
	for id, want := range map[string]string{first: "created ready", own: "created ready", half: "created ready", weak: "absent failed dest_box_password_rules",
		sales: "absent failed dest_box_name_taken", keep: "present draft", other: "- draft"} {
		if s := state(id); s != want {
			t.Errorf("created: %s, want %s", s, want)
		}
	}
	if n := p.str(`SELECT count(*)::text FROM dest_admins`); n != "0" {
		t.Error("the administrator access was kept")
	}
	if n := p.str(`SELECT count(*)::text FROM audit_log WHERE action = 'mailbox.created'`); n != "4" {
		t.Errorf("%s creations in the audit log", n)
	}
	if !opens(t, "keep@second.test", "Kept-by-owner-1") {
		t.Error("the existing mailbox was changed")
	}

	take := func() [][2]string {
		pub, priv, _ := nacl.GenerateKey(rand.Reader)
		id, why := a.task("handover", pub[:])
		if why != "" {
			t.Fatal(why)
		}
		var sealed []byte
		if err := p.owner.QueryRow(bg, `SELECT result FROM tasks WHERE id = $1`, id).Scan(&sealed); err != nil {
			t.Fatal(err)
		}
		raw, ok := nacl.OpenAnonymous(nil, sealed, pub, priv)
		var list [][2]string
		if !ok || json.Unmarshal(raw, &list) != nil {
			t.Fatal("unreadable handover")
		}
		return list
	}
	dump := must("exec", dbName, "pg_dump", "-U", "postgres", "mailportage")
	logs, _ := sh("logs", p.runner)
	list := take()
	if len(list) != 3 {
		t.Errorf("%d passwords, want new1, New2 and halfway", len(list))
	}
	for _, l := range list {
		if !opens(t, l[0], l[1]) {
			t.Errorf("the password of %s does not open it", l[0])
		}
		if strings.Contains(dump+logs, l[1]) || strings.Contains(dump, base64.StdEncoding.EncodeToString([]byte(l[1]))) {
			t.Error("generated password in the database or the logs")
		}
	}
	if strings.Contains(dump+logs, smAdmin) {
		t.Error("administrator password in the database or the logs")
	}
	if again := take(); len(again) != 0 {
		t.Error("the passwords were given twice")
	}

	a.sync(first)
	p.wait("copy", `SELECT state = 'success' FROM mailboxes WHERE id = $1`, first)

	// This edition stops at ten mailboxes, administrators included.
	for i := range 8 {
		a.box(fmt.Sprintf("more%d@source.test", i), fmt.Sprintf("more%d@second.test", i), "")
	}
	// The administration is at another address than the destination: a password
	// given for the destination must not go there, new ones may.
	given := a.box("given@source.test", "given@second.test", "Given-By-Customer-4")
	a.adminAt("webmail.second.test", smAdmin)
	if _, why := a.task("compare", nil); why != "" {
		t.Fatal(why)
	}
	if s := state(first); s != "created success" {
		t.Errorf("compared again: %s", s)
	}
	if _, why := a.task("create", nil); why != "dest_box_limit" {
		t.Errorf("beyond the limit: %q", why)
	}
	p.wait("tests", idle)
	if s := state(given); s != "absent failed dest_box_password_elsewhere" {
		t.Errorf("given password: %s", s)
	}
	if s := p.str(`SELECT string_agg(n || ' ' || x, ', ' ORDER BY x) FROM (SELECT count(*) n, presence || ' ' || coalesce(reason, state) x FROM mailboxes WHERE dest_user LIKE 'more%' GROUP BY 2) y`); s != "4 absent dest_box_limit, 4 created ready" {
		t.Errorf("limit: %s", s)
	}
}
