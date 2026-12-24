//go:build e2e

package e2e

import (
	"bufio"
	"crypto/tls"
	"fmt"
	"net"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// hostile is a mail server that lies. It accepts the password "yes" only.
func hostile(t *testing.T, list string, messages string, slow time.Duration) {
	t.Helper()
	cert, err := tls.LoadX509KeyPair(filepath.Join(labDir, "cert.pem"), filepath.Join(labDir, "key.pem"))
	if err != nil {
		t.Fatal(err)
	}
	ln, err := tls.Listen("tcp", ":993", &tls.Config{Certificates: []tls.Certificate{cert}})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { ln.Close() })
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go lie(c, list, messages, slow)
		}
	}()
}

func lie(c net.Conn, list, messages string, slow time.Duration) {
	defer c.Close()
	fmt.Fprint(c, "* OK ready\r\n")
	r := bufio.NewReader(c)
	for {
		l, err := r.ReadString('\n')
		if err != nil {
			return
		}
		tag, cmd, _ := strings.Cut(strings.TrimSpace(l), " ")
		up := strings.ToUpper(cmd)
		switch {
		case strings.HasPrefix(up, "CAPABILITY"):
			fmt.Fprint(c, "* CAPABILITY IMAP4rev1\r\n")
		case strings.HasPrefix(up, "LOGIN"):
			if !strings.Contains(cmd, "yes") {
				fmt.Fprintf(c, "%s NO account is disabled\r\n", tag)
				continue
			}
		case strings.HasPrefix(up, "LIST"):
			fmt.Fprint(c, list)
		case strings.HasPrefix(up, "STATUS"):
			time.Sleep(slow)
			fmt.Fprintf(c, "* STATUS x (MESSAGES %s)\r\n", messages)
		case strings.HasPrefix(up, "LOGOUT"):
			fmt.Fprintf(c, "* BYE\r\n%s OK\r\n", tag)
			return
		case strings.HasPrefix(up, "NOOP"), strings.HasPrefix(up, "ID"):
		default:
			fmt.Fprintf(c, "%s BAD no\r\n", tag)
			continue
		}
		fmt.Fprintf(c, "%s OK done\r\n", tag)
	}
}

func (x *tenant) check(mailbox string) {
	x.enter()
	x.p.exec(x.p.app, `INSERT INTO runs (tenant_id, mailbox_id, kind) VALUES ($1, $2, 'check')`, x.id, mailbox)
}

// fromEvil stores an account whose source is the hostile server.
func (x *tenant) fromEvil(name, dest, sourcePassword, destPassword string) string {
	x.enter()
	var id string
	if err := x.p.app.QueryRow(bg, `INSERT INTO mailboxes (tenant_id, transfer_id, source_user, dest_user, source_host) VALUES ($1, $2, $3, $4, $5) RETURNING id`,
		x.id, x.transfer, name, dest, evilHost).Scan(&id); err != nil {
		x.p.t.Fatal(err)
	}
	const put = `INSERT INTO secrets (mailbox_id, tenant_id, side, sealed) VALUES ($1, $2, $3, $4)`
	x.p.exec(x.p.app, put, id, x.id, "source", x.sealFor(id, "source", evilHost, name, sourcePassword))
	x.p.exec(x.p.app, put, id, x.id, "dest", x.sealFor(id, "dest", dovHost, dest, destPassword))
	return id
}

// Folder names with a NUL byte, forged log lines and absurd counts must neither
// keep a run open nor take the place of other customers.
func TestHostileServerCannotHoldTheService(t *testing.T) {
	forged := "x\r\nHost1 folder 1/1 [a\x00b] Size: 1 Messages: 1 \r\nFolder 1/1 [a\x00b] -> [x]\r\n"
	hostile(t, "* LIST () \"/\" INBOX\r\n* LIST () \"/\" \"a\x00b\"\r\n* LIST () \"/\" {"+fmt.Sprint(len(forged))+"}\r\n"+forged+"\r\n", "900000000", 0)
	p := newPlatform(t)
	a, b := p.tenant("A", "imap"), p.tenant("B", "imap")
	first := a.fromEvil("e1@hostile.test", "e1@dovecot.test", "yes", pass)
	second := a.fromEvil("e2@hostile.test", "e2@dovecot.test", "yes", pass)
	a.check(first)
	a.check(second)
	p.start()
	p.wait("the end of the hostile runs", `SELECT count(*) = 2 FROM (SELECT DISTINCT mailbox_id FROM runs WHERE state = 'done') x`)
	time.Sleep(3 * time.Second)
	t.Log(p.str(`SELECT string_agg(concat_ws(' ', state, status, reason, memory_mb), ', ') FROM runs`))
	if s := p.str(`SELECT string_agg(DISTINCT reason, ',') FROM runs WHERE state = 'done' AND report IS NULL`); s != "" {
		t.Errorf("a result could not be saved: %s", s)
	}
	if n := p.str(`SELECT count(*)::text FROM runs WHERE report::text LIKE '%a?b%'`); n == "0" {
		t.Error("the strange folder is not reported")
	}
	if n := p.str(`SELECT coalesce(max(m), 0)::text FROM (SELECT sum(memory_mb) m FROM runs WHERE state = 'running' GROUP BY tenant_id) x`); n > "4096" && len(n) >= 4 {
		t.Errorf("%s MB held", n)
	}
	open(t, srcHost, "calm@source.test").fill("INBOX", "calm", 2, 500)
	calm := b.mailbox("calm@source.test", "calm@dovecot.test", pass)
	b.sync(calm)
	p.wait("the copy of another customer", `SELECT state = 'success' FROM mailboxes WHERE id = $1`, calm)
}

// Every refused password counts, whatever the source server answers and even
// when many checks are queued at once.
func TestGuessesAreCounted(t *testing.T) {
	hostile(t, "* LIST () \"/\" INBOX\r\n", "1", 0)
	p := newPlatform(t)
	p.exec(p.admin, `UPDATE tenants SET max_running = 1`)
	a := p.tenant("A", "imap")
	p.exec(p.admin, `UPDATE tenants SET max_running = 1`)
	for i := range 9 {
		// the same source account, a different password each time
		a.check(a.mailbox("victim@source.test", fmt.Sprintf("g%d@dovecot.test", i), fmt.Sprintf("guess-%d", i)))
	}
	p.start()
	p.wait("the guesses", idle)
	if s := p.str(`SELECT string_agg(reason || ' ' || n, ', ' ORDER BY reason) FROM (SELECT reason, count(*) n FROM runs GROUP BY 1) x`); s != "source_auth 5, too_many_attempts 4" {
		t.Error(s)
	}

	// The source hides behind its own refusal: the destination is not even tried.
	b := p.tenant("B", "imap")
	b.check(b.fromEvil("no@hostile.test", "hidden@dovecot.test", "no", "wrong"))
	p.wait("hidden", idle)
	if s := p.str(`SELECT string_agg(reason, ',') FROM runs WHERE tenant_id = $1`, b.id); s != "source_account_blocked" {
		t.Error(s)
	}
	if n := p.str(`SELECT count(*)::text FROM auth_failures WHERE account = account_key('dest', $1, 'hidden@dovecot.test')`, dovHost); n != "0" {
		t.Error("the destination was tried after the refusal of the source")
	}

	// Removing the account while it is tested does not erase the refusal.
	gone := b.mailbox("gone@source.test", "gone@dovecot.test", "wrong")
	b.check(gone)
	p.wait("started", `SELECT state <> 'queued' FROM runs WHERE mailbox_id = $1`, gone)
	b.enter()
	p.exec(p.app, `DELETE FROM mailboxes WHERE id = $1`, gone)
	p.wait("counted", `SELECT count(*) > 0 FROM auth_failures WHERE account = account_key('source', $1, 'gone@source.test')`, srcHost)
}

// A slow check of one customer does not hold the mailbox of another one.
func TestASlowCheckHoldsNobody(t *testing.T) {
	hostile(t, "* LIST () \"/\" INBOX\r\n", "1", 25*time.Second)
	p := newPlatform(t)
	a, b := p.tenant("A", "imap"), p.tenant("B", "imap")
	open(t, srcHost, "owner@source.test").fill("INBOX", "own", 2, 500)
	slow := a.fromEvil("slow@hostile.test", "owner@dovecot.test", "yes", "wrong")
	a.check(slow)
	p.start()
	p.wait("the slow check", `SELECT state = 'running' FROM runs WHERE mailbox_id = $1`, slow)
	mine := b.mailbox("owner@source.test", "owner@dovecot.test", pass)
	b.sync(mine)
	p.wait("the copy", `SELECT state = 'success' FROM mailboxes WHERE id = $1`, mine)
	if s := p.str(`SELECT state FROM runs WHERE mailbox_id = $1`, slow); s != "running" {
		t.Logf("the slow check was already %s", s)
	}
}
