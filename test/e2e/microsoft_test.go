//go:build e2e

package e2e

import (
	"strconv"
	"strings"
	"sync"
	"testing"

	"mailportage/internal/engine"
	"mailportage/internal/msoauth"
	"mailportage/internal/outcome"
	"mailportage/internal/progress"
)

const directory = "11111111-2222-3333-4444-555555555555"

func cloud(dst string, rate int) (*engine.Engine, engine.Request) {
	e := *eng
	e.Rate = rate
	e.Microsoft = msoauth.Client{Authority: "http://mp-lab-ms"}
	rq := request("cloud@source.test", dovHost, dst)
	rq.Source.Password = ""
	rq.Source.Microsoft = &msoauth.App{Directory: directory, ClientID: directory, Secret: "lab-client-secret"}
	return &e, rq
}

// The copy lasts longer than several tokens, and the server drops the
// connection after the first one has expired.
func TestMicrosoftTokenIsRenewedDuringTheCopy(t *testing.T) {
	microsoft(t, 8)
	open(t, srcHost, "cloud@source.test").fill("INBOX", "c", 200, 40_000)
	saved := eng
	defer func() { eng = saved }()
	e, rq := cloud("cloud1@dovecot.test", 500_000)
	eng = e
	var once sync.Once
	var logs strings.Builder
	logins := func() int {
		o, _ := sh("logs", "mp-lab-src")
		return strings.Count(o, "Logged in: user=<cloud@source.test>, method=XOAUTH2")
	}
	before := logins()
	r := run(t, bg, rq, engine.Events{
		Log: func(l string) { logs.WriteString(l + "\n") },
		Progress: func(s progress.State) {
			if s.Copied >= 130 {
				once.Do(func() { go must("exec", "mp-lab-src", "/dovecot/bin/doveadm", "kick", "cloud@source.test") })
			}
		}})
	expect(t, r, outcome.Success, 200)
	exact(t, open(t, dovHost, "cloud1@dovecot.test").marks("INBOX"), 200)
	rq.Source.User = "not-in-the-list@source.test"
	if other := run(t, bg, rq, engine.Events{}); other.Reason != "source_mailbox_not_allowed" || other.Retry {
		t.Errorf("mailbox outside the list: %s", other.Reason)
	}
	if n, _ := strconv.Atoi(labms("issued")); n < 3 {
		t.Errorf("%d tokens requested", n)
	}
	if n := logins() - before; n < 3 { // check, copy, and at least one reconnection
		t.Errorf("%d sign-ins: the connection was not cut", n)
	}
	if strings.Contains(logs.String(), "lab-token") || strings.Contains(logs.String(), "lab-client-secret") {
		t.Error("token or secret in the log")
	}
}

// The administrator removes the access in the middle of the copy.
func TestMicrosoftAccessRemoved(t *testing.T) {
	microsoft(t, 6)
	src := open(t, srcHost, "cloud@source.test")
	if src.count("INBOX") < 100 {
		src.fill("INBOX", "c", 200, 40_000)
	}
	saved := eng
	defer func() { eng = saved }()
	e, rq := cloud("cloud2@dovecot.test", 400_000)
	eng = e
	var revoke, kick sync.Once
	refused := func() int {
		o, _ := sh("logs", "mp-lab-src")
		return strings.Count(o, "(auth failed, ")
	}
	before := refused()
	r := run(t, bg, rq, engine.Events{Progress: func(s progress.State) {
		if s.Copied >= 5 {
			revoke.Do(func() { labms("revoke") })
		}
		if s.Copied >= 120 {
			kick.Do(func() { go must("exec", "mp-lab-src", "/dovecot/bin/doveadm", "kick", "cloud@source.test") })
		}
	}})
	if r.Status != outcome.Failed || r.Reason != "source_auth" || r.Retry {
		t.Errorf("got %s %s retry=%v code=%d", r.Status, r.Reason, r.Retry, r.Code)
	}
	if n := refused() - before; n < 1 || n > 2 {
		t.Errorf("a refused access was tried %d times", n)
	} else {
		t.Logf("%d refused sign-in", n)
	}
	if r = run(t, bg, rq, engine.Events{}); r.Reason != "source_ms_secret_invalid" {
		t.Errorf("next run: %s", r.Reason)
	}
}
