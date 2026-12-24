//go:build e2e

package e2e

import (
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"os/exec"
	"strings"
	"sync"
	"testing"
	"time"

	"mailportage/internal/engine"
	"mailportage/internal/folders"
	"mailportage/internal/outcome"
	"mailportage/internal/progress"
)

var bg = context.Background()

func expect(t *testing.T, r engine.Result, s outcome.Status, transferred int64) {
	t.Helper()
	if r.Status != s || r.State.Transferred != transferred {
		t.Fatalf("got %s (%s) with %d transferred, want %s with %d", r.Status, r.Reason, r.State.Transferred, s, transferred)
	}
}

func exact(t *testing.T, got map[string]int, want int) {
	t.Helper()
	for m, n := range got {
		if n != 1 {
			t.Errorf("message %s present %d times", m, n)
		}
	}
	if len(got) != want {
		t.Errorf("%d different messages, want %d", len(got), want)
	}
}

func dests() map[string][2]string {
	return map[string][2]string{"SmarterMail": {smHost, "u1@smarter.test"}, "Dovecot": {dovHost, "u1@dovecot.test"}}
}

// Required tests 1, 2 and 3.
func TestDelta(t *testing.T) {
	for name, d := range dests() {
		t.Run(name, func(t *testing.T) {
			user := "delta-" + strings.ToLower(name) + "@source.test"
			src := open(t, srcHost, user)
			src.cmd(`CREATE "Clients/Soci&AOk-t&AOk- G&AOk-n&AOk-rale"`)
			src.fill("INBOX", "a", 12, 2000)
			src.fill("Clients/Soci&AOk-t&AOk- G&AOk-n&AOk-rale", "c", 5, 500)
			rq := request(user, d[0], d[1])
			var last progress.State
			r := run(t, bg, rq, engine.Events{Progress: func(s progress.State) { last = s }})
			expect(t, r, outcome.Success, 17)
			if p, ok := last.Percent(); !ok || p != 100 {
				t.Errorf("final progress %v %v", p, ok)
			}
			expect(t, run(t, bg, rq, engine.Events{}), outcome.Success, 0)

			dst := open(t, d[0], d[1])
			dst.add("INBOX", "", message("only-on-destination", 100))
			src.fill("INBOX", "new", 3, 300)
			expect(t, run(t, bg, rq, engine.Events{}), outcome.Success, 3)
			got := dst.marks("INBOX")
			if got["only-on-destination"] != 1 {
				t.Error("a message received on the destination was lost")
			}
			exact(t, got, 16)
			exact(t, dst.marks("Clients/Soci&AOk-t&AOk- G&AOk-n&AOk-rale"), 5)
		})
	}
}

// Required test 4: the copy is cut in three different ways, then resumed.
func TestCutThenResume(t *testing.T) {
	user, dstUser := "cut@source.test", "u2@smarter.test"
	open(t, srcHost, user).fill("INBOX", "m", 60, 20_000)
	rq := request(user, smHost, dstUser)
	name := engine.LockName(smHost, dstUser)
	slow := *eng
	slow.Rate = 300_000
	saved := eng
	defer func() { eng = saved }()
	for step, target := range []string{name, name + "-relay"} {
		eng = &slow
		var once sync.Once
		r := run(t, bg, rq, engine.Events{Progress: func(s progress.State) {
			if s.Copied >= 8 {
				once.Do(func() { go exec.Command("docker", "kill", "-s", "KILL", target).Run() })
			}
		}})
		if r.Status != outcome.Failed || !r.Retry {
			t.Fatalf("step %d: a cut run must be retried, got %s %s", step, r.Status, r.Reason)
		}
	}
	ctx, cancel := context.WithCancel(bg)
	r := run(t, ctx, rq, engine.Events{Progress: func(s progress.State) {
		if s.Copied >= 5 {
			cancel()
		}
	}})
	if r.Status != outcome.Stopped || r.Took > 25*time.Second {
		t.Errorf("asked to stop, got %s %s in %s", r.Status, r.Reason, r.Took)
	}
	eng = saved
	r = run(t, bg, rq, engine.Events{})
	if r.Status != outcome.Success || r.State.Transferred == 0 || r.State.Transferred >= 60 {
		t.Errorf("resume: %s %d", r.Status, r.State.Transferred)
	}
	dst := open(t, smHost, dstUser)
	exact(t, dst.marks("INBOX"), 60)
}

// Messages without Message-Id, without any header, and twins.
func TestDifficultMessages(t *testing.T) {
	for name, d := range map[string][2]string{"SmarterMail": {smHost, "u3@smarter.test"}, "Dovecot": {dovHost, "u3@dovecot.test"}} {
		t.Run(name, func(t *testing.T) {
			user := "odd-" + strings.ToLower(name) + "@source.test"
			src := open(t, srcHost, user)
			noID := func(mark string) string {
				return "From: a@example.com\r\nDate: Mon, 02 Nov 2026 10:00:00 +0000\r\nSubject: s\r\nX-Mark: " + mark + "\r\n\r\nbody " + mark + "\r\n"
			}
			src.add("INBOX", "", noID("noid1"))
			src.add("INBOX", "", noID("noid2"))
			src.add("INBOX", "", "\r\nbody without any header\r\n")
			src.add("INBOX", `\Seen`, message("seen", 100))
			src.add("INBOX", `\Deleted`, message("deleted", 100))
			src.add("INBOX", "", message("empty-body", 0))
			rq := request(user, d[0], d[1])
			first := run(t, bg, rq, engine.Events{})
			second := run(t, bg, rq, engine.Events{})
			dst := open(t, d[0], d[1])
			t.Logf("copied %d then %d, destination holds %d: %v", first.State.Transferred, second.State.Transferred, dst.count("INBOX"), dst.marks("INBOX"))
			if first.State.Transferred != 6 || second.State.Transferred != 0 || dst.count("INBOX") != 6 {
				t.Error("messages lost or duplicated")
			}
			exact(t, dst.marks("INBOX"), 5)
			dst.count("INBOX")
			if o := dst.cmd("SEARCH DELETED"); strings.TrimSpace(o) != "* SEARCH" {
				t.Errorf("deletion mark was copied: %q", o)
			}
		})
	}
}

// Two different messages that share a Message-Id must not be silently lost.
func TestSharedMessageID(t *testing.T) {
	user := "twins@source.test"
	src := open(t, srcHost, user)
	for i := range 2 {
		src.add("INBOX", "", fmt.Sprintf("Received: from host%d by mx; Mon, 02 Nov 2026 10:00:0%d +0000\r\n", i, i)+
			strings.Replace(message(fmt.Sprintf("twin%d", i), 50), fmt.Sprintf("<twin%d@", i), "<same@", 1))
	}
	src.add("INBOX", "", message("copy", 50))
	src.add("INBOX", "", message("copy", 50))
	for _, d := range [][2]string{{dovHost, "u8@dovecot.test"}, {smHost, "u8@smarter.test"}} {
		rq := request(user, d[0], d[1])
		r := run(t, bg, rq, engine.Events{})
		expect(t, r, outcome.Warnings, 2)
		if r.State.SourceDups != 2 || r.Reason != "duplicates_ignored" {
			t.Error("ignored messages must be reported")
		}
		expect(t, run(t, bg, rq, engine.Events{}), outcome.Warnings, 0)
		exact(t, open(t, d[0], d[1]).marks("INBOX"), 2)
	}
}

func TestGmailLikeSource(t *testing.T) {
	user, dstUser := "gmail@source.test", "u4@smarter.test"
	src := open(t, srcHost, user)
	all, sent := "[Gmail]/Tous les messages", "[Gmail]/Messages envoy&AOk-s"
	for _, f := range []string{all, sent, "[Gmail]/Corbeille", "[Gmail]/Suivis", "Projet"} {
		src.cmd(`CREATE "` + f + `"`)
	}
	put := func(mark string, in ...string) {
		for _, f := range in {
			src.add(f, "", message(mark, 200))
		}
	}
	put("inbox-only", "INBOX", all)
	put("two-labels", "INBOX", "Projet", all)
	put("starred", "INBOX", "[Gmail]/Suivis", all)
	put("sent", sent, all)
	put("archived-1", all)
	put("archived-2", all)
	put("binned", "[Gmail]/Corbeille")
	rq := request(user, smHost, dstUser)
	rq.Folders = folders.Options{Google: true}
	t.Log(src.cmd(`LIST "" "*"`))
	r := run(t, bg, rq, engine.Events{})
	t.Logf("plan %+v", r.Plan)
	expect(t, r, outcome.Success, 6)
	expect(t, run(t, bg, rq, engine.Events{}), outcome.Success, 0)
	dst := open(t, smHost, dstUser)
	t.Log(dst.cmd(`LIST "" "*"`))
	exact(t, dst.marks("INBOX"), 3)
	exact(t, dst.marks("Sent Items"), 1)
	exact(t, dst.marks("Archives"), 2)
	exact(t, dst.marks("Deleted Items"), 0)
}

func TestAfterCutoverKeepsReadState(t *testing.T) {
	user, dstUser := "flags@source.test", "u5@smarter.test"
	open(t, srcHost, user).fill("INBOX", "f", 2, 50)
	rq := request(user, smHost, dstUser)
	expect(t, run(t, bg, rq, engine.Events{}), outcome.Success, 2)
	dst := open(t, smHost, dstUser)
	dst.count("INBOX")
	dst.cmd(`STORE 1 +FLAGS (\Seen)`)
	rq.AfterCutover = true
	expect(t, run(t, bg, rq, engine.Events{}), outcome.Success, 0)
	dst.count("INBOX")
	if o := dst.cmd("SEARCH SEEN"); strings.TrimSpace(o) != "* SEARCH 1" {
		t.Errorf("read state lost: %q", o)
	}
}

func TestTransferLimitPauses(t *testing.T) {
	user, dstUser := "limit@source.test", "u6@smarter.test"
	open(t, srcHost, user).fill("INBOX", "q", 10, 10_000)
	rq := request(user, smHost, dstUser)
	rq.MaxBytes = 35_000
	r := run(t, bg, rq, engine.Events{})
	if r.Status != outcome.Paused || r.Code != 118 {
		t.Fatalf("%s %d", r.Status, r.Code)
	}
	rq.MaxBytes = 0
	if r = run(t, bg, rq, engine.Events{}); r.Status != outcome.Success {
		t.Fatal(r.Status)
	}
	exact(t, open(t, smHost, dstUser).marks("INBOX"), 10)
}

func TestRefusals(t *testing.T) {
	user := "refuse@source.test"
	open(t, srcHost, user)
	base := request(user, dovHost, "refuse@dovecot.test")
	check := func(name, reason string, e *engine.Engine, change func(*engine.Request)) {
		t.Run(name, func(t *testing.T) {
			saved := eng
			defer func() { eng = saved }()
			if e != nil {
				eng = e
			}
			rq := base
			change(&rq)
			r := run(t, bg, rq, engine.Events{})
			if r.Status != outcome.Failed || r.Reason != reason {
				t.Errorf("got %s %s (%s / %s)", r.Status, r.Reason, r.Source.Detail, r.Dest.Detail)
			}
			if strings.HasSuffix(reason, "_auth") && r.Retry {
				t.Error("a refused password must never be retried")
			}
			if strings.Contains(r.Source.Detail+r.Dest.Detail, "wrong-secret") {
				t.Error("password in the report")
			}
		})
	}
	check("source password", "source_auth", nil, func(r *engine.Request) { r.Source.Password = "wrong-secret" })
	check("destination password", "dest_auth", nil, func(r *engine.Request) { r.Dest.Password = "wrong-secret" })
	closed := *eng
	closed.AllowCIDR = nil // production setting: the lab has private addresses
	check("internal address", "source_address_forbidden", &closed, func(*engine.Request) {})
	untrusted := *eng
	untrusted.ExtraCA = nil
	check("unknown certificate", "source_tls", &untrusted, func(*engine.Request) {})
	check("unknown server", "source_unreachable", nil, func(r *engine.Request) { r.Source.Host = "nowhere.source.test" })
}

// The secrets must not be visible while the job runs, nor afterwards; and the
// job must not reach anything but its gateway.
func TestSecretsAndIsolationWhileRunning(t *testing.T) {
	user, dstUser := "secret@source.test", "u7@smarter.test"
	open(t, srcHost, user).fill("INBOX", "s", 40, 20_000)
	slow := *eng
	slow.Rate = 300_000
	saved := eng
	eng = &slow
	defer func() { eng = saved }()
	name := engine.LockName(smHost, dstUser)
	var once sync.Once
	var seen strings.Builder
	var busy error
	var reach string
	var logs strings.Builder
	var wg sync.WaitGroup
	r := run(t, bg, request(user, smHost, dstUser), engine.Events{
		Log: func(l string) { logs.WriteString(l + "\n") },
		Progress: func(s progress.State) {
			if s.Copied < 3 {
				return
			}
			once.Do(func() {
				wg.Go(func() {
					for _, a := range [][]string{{"inspect", name, name + "-relay"}, {"top", name, "-eo", "pid,args"}, {"logs", name + "-relay"},
						{"exec", name, "cat", "/proc/1/environ"}, {"exec", name, "sh", "-c", "cat /proc/*/cmdline"}} {
						o, _ := sh(a...)
						seen.WriteString(o)
					}
					_, busy = slow.Run(bg, request(user, smHost, strings.ToUpper(dstUser)), engine.Events{})
					reach, _ = sh("exec", name, "sh", "-c",
						`id -u; touch /x 2>&1; for h in 1.1.1.1:443 `+gateway(name)+`:22; do timeout 3 perl -MIO::Socket::INET -e 'print IO::Socket::INET->new(PeerAddr=>$ARGV[0],Timeout=>2)?"OPEN\n":"closed\n"' $h; done`)
				})
			})
		}})
	wg.Wait()
	expect(t, r, outcome.Success, 40)
	if seen.Len() < 1000 {
		t.Fatal("nothing was inspected")
	}
	all := seen.String() + logs.String()
	for _, s := range []string{pass, strings.TrimSpace(pass), base64.StdEncoding.EncodeToString([]byte(pass)), `s#$H`} {
		if strings.Contains(all, s) {
			t.Errorf("secret visible (%d characters)", len(s))
		}
	}
	if !errors.Is(busy, engine.ErrBusy) {
		t.Errorf("second run on the same mailbox: %v", busy)
	}
	t.Logf("inside the job: %q", reach)
	if !strings.HasPrefix(reach, "65534") || strings.Contains(reach, "OPEN") || !strings.Contains(strings.ToLower(reach), "read-only") {
		t.Error("job container is not isolated")
	}
	time.Sleep(200 * time.Millisecond)
	if left, _ := sh("ps", "-aq", "--filter", "label=mp.role"); left != "" {
		t.Errorf("containers left behind: %s", left)
	}
	if left, _ := sh("network", "ls", "-q", "--filter", "label=mp.role"); left != "" {
		t.Errorf("networks left behind: %s", left)
	}
}

func gateway(network string) string {
	o, _ := sh("network", "inspect", "-f", "{{(index .IPAM.Config 0).Subnet}}", network)
	base, _, _ := strings.Cut(o, "/")
	return base[:strings.LastIndex(base, ".")] + ".1"
}
