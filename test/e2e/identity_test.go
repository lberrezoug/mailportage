//go:build e2e

package e2e

import (
	"fmt"
	"strings"
	"testing"

	"mailportage/internal/engine"
	"mailportage/internal/outcome"
)

// Message-Id forms seen in real mailboxes. A server that rewrites one of them
// would get a new copy at every run.
var oddIDs = []string{
	"Message-ID:\r\n <folded@EXCHANGE.example.com>",
	"Message-ID:\r\n\t<tab@example.com>",
	"Message-Id: nobrackets@example.com",
	"message-id: <UPPER.Case@Example.COM>",
	"Message-ID:   <spaces@example.com>  ",
	"Message-ID:<nospace@example.com>",
	"Message-ID: <with space@example.com>",
	"Message-ID: <a@example.com> (comment)",
	"Message-ID: <>",
	"Message-ID: ",
	"Message-ID: <" + strings.Repeat("long", 80) + "@example.com>",
	"Message-ID: <accent\xc3\xa9@example.com>",
	"Message-ID: [bracket@example.com]",
	"Message-ID: <quote\"d@example.com>",
	"Message-ID: <noat>",
	"X-None: 1",
	"Received: from a by b; Mon, 02 Nov 2026 10:00:01 +0000",
}

// Malformed identifiers that SmarterMail 9847 rewrites: they are copied again at
// each run. This test fails when a new version fixes it, or when another form breaks.
var rewrittenIDs = []string{
	"Message-ID: <first@example.com>\r\nMessage-ID: <second@example.com>",
	"Message-ID: <latin\xe9@example.com>",
}

func addWithIDs(src *box, ids []string) {
	for i, id := range ids {
		src.add("INBOX", "", fmt.Sprintf("From: a@example.com\r\nSubject: odd %d\r\nX-Mark: id%d\r\n%s\r\nDate: Mon, 02 Nov 2026 10:00:00 +0000\r\n\r\nbody\r\n", i, i, id))
	}
}

func TestKnownLimitRewrittenIDs(t *testing.T) {
	src := open(t, srcHost, "limits@source.test")
	addWithIDs(src, rewrittenIDs)
	rq := request("limits@source.test", smHost, "u4@smarter.test")
	expect(t, run(t, bg, rq, engine.Events{}), outcome.Success, 2)
	expect(t, run(t, bg, rq, engine.Events{}), outcome.Success, 2)
}

func TestOddMessageIDs(t *testing.T) {
	user, dstUser := "ids@source.test", "u9@smarter.test"
	src := open(t, srcHost, user)
	addWithIDs(src, oddIDs)
	rq := request(user, smHost, dstUser)
	first := run(t, bg, rq, engine.Events{})
	second := run(t, bg, rq, engine.Events{})
	dst := open(t, smHost, dstUser)
	got := dst.marks("INBOX")
	for i, id := range oddIDs {
		if n := got[fmt.Sprintf("id%d", i)]; n != 1 {
			t.Errorf("%d copies of %.60q", n, id)
		}
	}
	if t.Failed() {
		src.count("INBOX")
		t.Log(src.cmd("FETCH 1:* (BODY.PEEK[HEADER.FIELDS (Message-Id)])"))
		t.Log(dst.cmd("FETCH 1:* (BODY.PEEK[HEADER.FIELDS (Message-Id)])"))
	}
	expect(t, first, outcome.Success, int64(len(oddIDs)))
	expect(t, second, outcome.Success, 0)
}
